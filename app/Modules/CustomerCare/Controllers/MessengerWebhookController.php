<?php

namespace App\Modules\CustomerCare\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\CustomerCare\Models\CcConversation;
use App\Modules\CustomerCare\Models\CcCustomer;
use App\Modules\CustomerCare\Models\CcMessage;
use App\Modules\CustomerCare\Services\MessengerService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class MessengerWebhookController extends Controller
{
    /**
     * Verify Facebook Messenger webhook subscription with Meta.
     */
    public function verify(Request $request): Response|JsonResponse
    {
        $mode = $request->input('hub_mode')
            ?? $request->query('hub_mode')
            ?? $request->input('hub.mode')
            ?? $request->query('hub.mode');

        $token = $request->input('hub_verify_token')
            ?? $request->query('hub_verify_token')
            ?? $request->input('hub.verify_token')
            ?? $request->query('hub.verify_token');

        $challenge = $request->input('hub_challenge')
            ?? $request->query('hub_challenge')
            ?? $request->input('hub.challenge')
            ?? $request->query('hub.challenge');

        $verifyToken = trim((string) config('services.facebook.verify_token'));
        $receivedToken = trim((string) $token);

        $isModeValid = $mode === 'subscribe';
        $isTokenValid = $verifyToken !== ''
            && $receivedToken !== ''
            && hash_equals($verifyToken, $receivedToken);

        if (empty($mode)) {
            Log::debug('Facebook Messenger webhook visited without hub_mode', [
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return response()->json([
                'status' => 'active',
                'service' => 'Customer Care Facebook Messenger Webhook',
                'timestamp' => now()->toIso8601String(),
                'configuration' => [
                    'verify_token_configured' => $verifyToken !== '',
                    'page_id_configured' => !empty(config('services.facebook.page_id')),
                    'page_token_configured' => !empty(config('services.facebook.page_access_token')),
                    'app_secret_configured' => !empty(config('services.facebook.app_secret')),
                    'api_version' => config('services.facebook.api_version'),
                ],
                'callback_url' => url('/api/customer-care/messenger/webhook'),
                'message' => 'Facebook Messenger Webhook endpoint is active and ready for Meta registration.',
            ], 200);
        }

        if ($isModeValid && $isTokenValid && $challenge !== null) {
            Log::info('Facebook Messenger webhook verified successfully', [
                'hub_mode' => $mode,
                'ip' => $request->ip(),
            ]);

            return response((string) $challenge, 200)
                ->header('Content-Type', 'text/plain; charset=utf-8');
        }

        Log::warning('Facebook Messenger webhook verification failed', [
            'mode_received' => $mode,
            'token_received' => $receivedToken ? '[REDACTED]' : null,
            'mode_valid' => $isModeValid,
            'token_valid' => $isTokenValid,
            'ip' => $request->ip(),
        ]);

        return response('Webhook verification failed', 403)
            ->header('Content-Type', 'text/plain; charset=utf-8');
    }

    /**
     * Receive incoming Facebook Messenger events from Meta.
     */
    public function receive(Request $request, MessengerService $messengerService): JsonResponse
    {
        Log::info('Facebook Messenger webhook POST event received', [
            'ip' => $request->ip(),
            'has_hub_signature' => $request->hasHeader('X-Hub-Signature-256'),
        ]);

        $appSecret = config('services.facebook.app_secret');

        if (!empty($appSecret)) {
            $signature = $request->header('X-Hub-Signature-256');
            $expectedSignature = 'sha256=' . hash_hmac('sha256', $request->getContent(), $appSecret);

            if (empty($signature) || !hash_equals($expectedSignature, $signature)) {
                Log::warning('Facebook Messenger webhook invalid signature', [
                    'ip' => $request->ip(),
                    'received_signature' => $signature,
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Invalid webhook signature.',
                ], 401);
            }
        }

        $payload = $request->json()->all();
        if (empty($payload)) {
            $payload = json_decode($request->getContent(), true) ?: $request->all();
        }

        $entries = $payload['entry'] ?? [];

        foreach ($entries as $entry) {
            $messagingEvents = $entry['messaging'] ?? [];

            foreach ($messagingEvents as $messaging) {
                $senderId = $messaging['sender']['id'] ?? null;
                $recipientId = $messaging['recipient']['id'] ?? null;
                $timestamp = $messaging['timestamp'] ?? null;

                // Handle incoming message
                if (!empty($messaging['message'])) {
                    $msgData = $messaging['message'];

                    // Ignore echo messages sent by the page itself
                    if (!empty($msgData['is_echo'])) {
                        continue;
                    }

                    $messageId = $msgData['mid'] ?? null;
                    $messageText = $msgData['text'] ?? null;
                    $attachments = $msgData['attachments'] ?? [];
                    $attachmentUrl = null;
                    $messageType = 'text';

                    if (!empty($attachments)) {
                        $firstAtt = $attachments[0] ?? [];
                        $messageType = $firstAtt['type'] ?? 'file';
                        $attachmentUrl = $firstAtt['payload']['url'] ?? null;
                        if (empty($messageText)) {
                            $messageText = '[' . ucfirst($messageType) . ' attachment]';
                        }
                    }

                    Log::info('Facebook Messenger incoming message', [
                        'from_psid' => $senderId,
                        'message_id' => $messageId,
                        'type' => $messageType,
                        'text' => $messageText,
                    ]);

                    try {
                        // 1. Resolve or create customer using facebook_id (PSID)
                        $customer = CcCustomer::where('facebook_id', $senderId)->first();

                        if (!$customer) {
                            $profile = $messengerService->getUserProfile((string) $senderId);
                            $name = trim(($profile['first_name'] ?? '') . ' ' . ($profile['last_name'] ?? ''));

                            $customer = CcCustomer::create([
                                'facebook_id' => $senderId,
                                'name' => !empty($name) ? $name : ('Facebook User ' . substr((string) $senderId, -4)),
                                'is_active' => true,
                            ]);
                        }

                        // 2. Resolve or create open conversation for Messenger
                        $conversation = CcConversation::firstOrCreate(
                            [
                                'customer_id' => $customer->id,
                                'channel' => 'messenger',
                                'status' => 'open',
                            ],
                            [
                                'channel_account_id' => (string) $recipientId,
                                'external_conversation_id' => (string) $senderId,
                                'last_message_at' => now(),
                                'last_message_preview' => Str::limit($messageText, 250),
                                'unread_count' => 0,
                            ]
                        );

                        // 3. Save message
                        CcMessage::firstOrCreate(
                            ['external_message_id' => $messageId],
                            [
                                'conversation_id' => $conversation->id,
                                'customer_id' => $customer->id,
                                'direction' => 'inbound',
                                'message_type' => $messageType,
                                'sender_type' => 'customer',
                                'sender_id' => null,
                                'message_body' => $messageText,
                                'attachment_url' => $attachmentUrl,
                                'delivery_status' => 'delivered',
                                'sent_at' => $timestamp ? Carbon::createFromTimestampMs((int) $timestamp) : now(),
                                'delivered_at' => now(),
                            ]
                        );

                        // 4. Update conversation
                        $conversation->increment('unread_count');
                        $conversation->update([
                            'last_message_at' => now(),
                            'last_message_preview' => Str::limit($messageText, 250),
                        ]);

                        // 5. Automatically reply to customer (identical to WhatsApp)
                        if (
                            $messageType === 'text' &&
                            !empty($senderId) &&
                            !empty($messageText) &&
                            !empty($messageId)
                        ) {
                            $reply = "Hello! Welcome to HalaMama Customer Care.\n\n"
                                . "Thank you for contacting us.\n"
                                . "Please share your order number so we can assist you.";

                            $autoReplyResult = $this->sendAutomaticReply(
                                $messengerService,
                                (string) $senderId,
                                $reply,
                                (string) $messageId
                            );

                            if (!empty($autoReplyResult['success']) && empty($autoReplyResult['duplicate']) && $conversation && $customer) {
                                try {
                                    $outboundId = $autoReplyResult['message_id'] ?? null;
                                    if ($outboundId) {
                                        CcMessage::firstOrCreate(
                                            ['external_message_id' => $outboundId],
                                            [
                                                'conversation_id' => $conversation->id,
                                                'customer_id' => $customer->id,
                                                'direction' => 'outbound',
                                                'message_type' => 'text',
                                                'sender_type' => 'system',
                                                'sender_id' => null,
                                                'message_body' => $reply,
                                                'delivery_status' => 'sent',
                                                'sent_at' => now(),
                                            ]
                                        );
                                    } else {
                                        CcMessage::create([
                                            'conversation_id' => $conversation->id,
                                            'customer_id' => $customer->id,
                                            'direction' => 'outbound',
                                            'message_type' => 'text',
                                            'sender_type' => 'system',
                                            'sender_id' => null,
                                            'message_body' => $reply,
                                            'delivery_status' => 'sent',
                                            'sent_at' => now(),
                                        ]);
                                    }

                                    $conversation->update([
                                        'last_message_at' => now(),
                                        'last_message_preview' => Str::limit($reply, 250),
                                    ]);
                                } catch (\Throwable $e) {
                                    Log::error('Failed to persist Messenger automatic reply message', ['error' => $e->getMessage()]);
                                }
                            }
                        }

                    } catch (\Throwable $e) {
                        Log::error('Failed to persist Facebook Messenger message: ' . $e->getMessage(), [
                            'message_id' => $messageId,
                            'sender_id' => $senderId,
                        ]);
                    }
                }

                // Handle delivery status update
                if (!empty($messaging['delivery'])) {
                    $mids = $messaging['delivery']['mids'] ?? [];
                    if (!empty($mids)) {
                        CcMessage::whereIn('external_message_id', $mids)
                            ->where('delivery_status', 'sent')
                            ->update([
                                'delivery_status' => 'delivered',
                                'delivered_at' => now(),
                            ]);
                    }
                }

                // Handle read status update
                if (!empty($messaging['read'])) {
                    $watermark = $messaging['read']['watermark'] ?? null;
                    if ($watermark && $senderId) {
                        $customer = CcCustomer::where('facebook_id', $senderId)->first();
                        if ($customer) {
                            CcMessage::where('customer_id', $customer->id)
                                ->where('direction', 'outbound')
                                ->where('delivery_status', '!=', 'read')
                                ->update([
                                    'delivery_status' => 'read',
                                    'read_at' => now(),
                                ]);
                        }
                    }
                }
            }
        }

        return response()->json(['status' => 'EVENT_RECEIVED'], 200);
    }

    /**
     * Get recent Facebook Messenger webhook logs.
     */
    public function logs(): JsonResponse
    {
        $logPath = storage_path('logs/laravel.log');

        if (!file_exists($logPath)) {
            return response()->json([
                'success' => true,
                'count' => 0,
                'logs' => [],
            ]);
        }

        $lines = file($logPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        $filtered = array_values(array_filter($lines, function ($line) {
            return str_contains($line, 'Facebook') || str_contains($line, 'Messenger');
        }));

        $recent = array_slice($filtered, -30);

        return response()->json([
            'success' => true,
            'count' => count($recent),
            'logs' => $recent,
        ]);
    }

    /**
     * Check and subscribe the Facebook Page to this App's Webhooks via Meta Graph API.
     * Route: GET /api/customer-care/messenger/subscribe
     */
    public function subscribe(): JsonResponse
    {
        $pageId = (string) config('services.facebook.page_id');
        $token = (string) config('services.facebook.page_access_token');
        $version = (string) (config('services.facebook.api_version') ?: 'v21.0');

        if (empty($pageId) || empty($token)) {
            return response()->json([
                'success' => false,
                'message' => 'PAGE_ID or PAGE_ACCESS_TOKEN is not configured.',
            ], 422);
        }

        try {
            // 1. Check current subscriptions
            $checkUrl = sprintf('https://graph.facebook.com/%s/%s/subscribed_apps', $version, $pageId);
            $checkRes = Http::withToken($token)->timeout(15)->get($checkUrl);

            // 2. Subscribe page to app with messaging fields
            $subscribeUrl = sprintf('https://graph.facebook.com/%s/%s/subscribed_apps', $version, $pageId);
            $subRes = Http::withToken($token)->timeout(15)->post($subscribeUrl, [
                'subscribed_fields' => 'messages,messaging_postbacks,message_deliveries,message_reads',
            ]);

            return response()->json([
                'success' => $subRes->successful(),
                'page_id' => $pageId,
                'api_version' => $version,
                'current_subscriptions' => $checkRes->json(),
                'subscribe_response' => $subRes->json(),
                'message' => $subRes->successful()
                    ? 'Page successfully subscribed to webhook messaging events!'
                    : 'Failed to subscribe page. Check Meta API error details above.',
            ], $subRes->status());
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error subscribing page: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Diagnose Facebook token and discover actual Facebook Page IDs.
     * Route: GET /api/customer-care/messenger/debug
     */
    public function debug(): JsonResponse
    {
        $configuredPageId = (string) config('services.facebook.page_id');
        $token = (string) config('services.facebook.page_access_token');
        $version = (string) (config('services.facebook.api_version') ?: 'v21.0');

        if (empty($token)) {
            return response()->json([
                'success' => false,
                'message' => 'FACEBOOK_PAGE_ACCESS_TOKEN is not configured.',
            ], 422);
        }

        try {
            // 1. Identify who this token belongs to (User or Page)
            $meRes = Http::withToken($token)->timeout(15)->get("https://graph.facebook.com/{$version}/me", [
                'fields' => 'id,name,category,link',
            ]);

            // 2. Discover all Facebook Pages managed by this token
            $accountsRes = Http::withToken($token)->timeout(15)->get("https://graph.facebook.com/{$version}/me/accounts", [
                'fields' => 'id,name,category,tasks,access_token',
            ]);

            $pagesFound = [];
            if ($accountsRes->successful() && !empty($accountsRes->json('data'))) {
                foreach ($accountsRes->json('data') as $p) {
                    $pagesFound[] = [
                        'page_id' => $p['id'] ?? null,
                        'page_name' => $p['name'] ?? null,
                        'category' => $p['category'] ?? null,
                        'tasks' => $p['tasks'] ?? [],
                        'has_page_token' => !empty($p['access_token']),
                    ];
                }
            }

            return response()->json([
                'success' => true,
                'configured_page_id' => $configuredPageId,
                'token_owner' => $meRes->json(),
                'available_pages' => $pagesFound,
                'raw_accounts_response' => $accountsRes->json(),
                'diagnosis' => [
                    'configured_id_matches_owner' => ($configuredPageId === ($meRes->json('id') ?? '')),
                    'owner_is_page' => !empty($meRes->json('category')),
                ],
            ], 200);

        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Diagnostics failed: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Synchronize existing conversations and messages from Facebook Messenger Graph API into the local database.
     * Route: GET/POST /api/customer-care/messenger/sync
     */
    public function sync(Request $request): JsonResponse
    {
        $pageId = (string) config('services.facebook.page_id');
        $token = (string) config('services.facebook.page_access_token');
        $version = (string) (config('services.facebook.api_version') ?: 'v21.0');

        if (empty($pageId) || empty($token)) {
            return response()->json([
                'success' => false,
                'message' => 'FACEBOOK_PAGE_ID or FACEBOOK_PAGE_ACCESS_TOKEN is not configured.',
            ], 422);
        }

        $limit = (int) ($request->input('limit') ?? 25);
        $syncedConversations = 0;
        $syncedMessages = 0;
        $errors = [];

        try {
            // 1. Fetch conversations from Meta Graph API
            $url = sprintf('https://graph.facebook.com/%s/%s/conversations', $version, $pageId);
            $res = Http::withToken($token)->timeout(25)->get($url, [
                'fields' => 'id,snippet,updated_time,participants',
                'limit' => $limit,
            ]);

            if ($res->failed()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to fetch conversations from Meta Graph API: ' . ($res->json('error.message') ?? 'Unknown error'),
                    'error' => $res->json(),
                ], $res->status());
            }

            $conversationsData = $res->json('data') ?? [];

            foreach ($conversationsData as $convData) {
                try {
                    $convId = $convData['id'] ?? null;
                    $snippet = $convData['snippet'] ?? null;
                    $updatedTime = !empty($convData['updated_time']) ? Carbon::parse($convData['updated_time']) : now();
                    $participants = $convData['participants']['data'] ?? [];

                    // Identify customer participant (id !== pageId)
                    $customerParticipant = null;
                    foreach ($participants as $p) {
                        if (($p['id'] ?? null) !== $pageId) {
                            $customerParticipant = $p;
                            break;
                        }
                    }

                    if (!$customerParticipant) {
                        continue;
                    }

                    $customerPsid = (string) $customerParticipant['id'];
                    $customerName = (string) ($customerParticipant['name'] ?? ('Facebook User ' . substr($customerPsid, -4)));

                    // 1. Customer
                    $customer = CcCustomer::where('facebook_id', $customerPsid)->first();
                    if (!$customer) {
                        $customer = CcCustomer::create([
                            'facebook_id' => $customerPsid,
                            'name' => $customerName,
                            'is_active' => true,
                        ]);
                    } elseif ($customer->name !== $customerName && !empty($customerName)) {
                        $customer->update(['name' => $customerName]);
                    }

                    // 2. Conversation
                    $conversation = CcConversation::firstOrCreate(
                        [
                            'customer_id' => $customer->id,
                            'channel' => 'messenger',
                            'status' => 'open',
                        ],
                        [
                            'channel_account_id' => $pageId,
                            'external_conversation_id' => $customerPsid,
                            'last_message_at' => $updatedTime,
                            'last_message_preview' => Str::limit($snippet, 250),
                            'unread_count' => 0,
                        ]
                    );

                    $conversation->update([
                        'last_message_at' => $updatedTime,
                        'last_message_preview' => Str::limit($snippet, 250),
                    ]);

                    $syncedConversations++;

                    // 3. Fetch messages for this conversation
                    $messagesUrl = sprintf('https://graph.facebook.com/%s/%s/messages', $version, $convId);
                    $msgRes = Http::withToken($token)->timeout(25)->get($messagesUrl, [
                        'fields' => 'id,message,created_time,from,attachments',
                        'limit' => 50,
                    ]);

                    if ($msgRes->successful()) {
                        $messages = $msgRes->json('data') ?? [];

                        foreach ($messages as $msg) {
                            $msgId = $msg['id'] ?? null;
                            if (empty($msgId)) {
                                continue;
                            }

                            $msgText = $msg['message'] ?? null;
                            $sender = $msg['from'] ?? [];
                            $senderId = $sender['id'] ?? null;
                            $isFromPage = ($senderId === $pageId);
                            $createdTime = !empty($msg['created_time']) ? Carbon::parse($msg['created_time']) : now();

                            $attachmentUrl = null;
                            $messageType = 'text';
                            $attachments = $msg['attachments']['data'] ?? [];
                            if (!empty($attachments)) {
                                $firstAtt = $attachments[0] ?? [];
                                $messageType = $firstAtt['type'] ?? 'file';
                                $attachmentUrl = $firstAtt['file_url'] ?? $firstAtt['image_data']['url'] ?? $firstAtt['video_data']['url'] ?? null;
                                if (empty($msgText)) {
                                    $msgText = '[' . ucfirst($messageType) . ' attachment]';
                                }
                            }

                            $direction = $isFromPage ? 'outbound' : 'inbound';
                            $senderType = $isFromPage ? 'agent' : 'customer';

                            $savedMsg = CcMessage::firstOrCreate(
                                ['external_message_id' => $msgId],
                                [
                                    'conversation_id' => $conversation->id,
                                    'customer_id' => $customer->id,
                                    'direction' => $direction,
                                    'message_type' => $messageType,
                                    'sender_type' => $senderType,
                                    'sender_id' => null,
                                    'message_body' => $msgText ?: '',
                                    'attachment_url' => $attachmentUrl,
                                    'delivery_status' => 'delivered',
                                    'sent_at' => $createdTime,
                                    'delivered_at' => $createdTime,
                                ]
                            );

                            if ($savedMsg->wasRecentlyCreated) {
                                $syncedMessages++;
                            }
                        }
                    }

                } catch (\Throwable $e) {
                    $errors[] = [
                        'conversation_id' => $convData['id'] ?? null,
                        'error' => $e->getMessage(),
                    ];
                }
            }

            return response()->json([
                'success' => true,
                'message' => "Successfully synced {$syncedConversations} conversations and {$syncedMessages} new messages from Facebook Messenger.",
                'synced_conversations' => $syncedConversations,
                'synced_messages' => $syncedMessages,
                'errors' => $errors,
            ], 200);

        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Sync error: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Send an automatic text reply to a customer via Facebook Messenger.
     */
    private function sendAutomaticReply(
        MessengerService $messengerService,
        string $recipientPsid,
        string $replyText,
        string $incomingMessageId
    ): array {
        $cacheKey = 'messenger_auto_reply_' . hash('sha256', $incomingMessageId);

        if (!Cache::add($cacheKey, 'processing', now()->addHours(24))) {
            Log::info('Messenger duplicate incoming message ignored for auto-reply', [
                'message_id' => $incomingMessageId,
                'recipient' => $recipientPsid,
            ]);

            return ['success' => true, 'duplicate' => true];
        }

        try {
            $apiResponse = $messengerService->sendText($recipientPsid, $replyText);

            return [
                'success' => true,
                'response' => $apiResponse,
                'message_id' => $apiResponse['message_id'] ?? null,
            ];
        } catch (\Throwable $e) {
            Cache::forget($cacheKey);
            Log::error('Failed to send Messenger automatic reply: ' . $e->getMessage(), [
                'recipient' => $recipientPsid,
                'incoming_message_id' => $incomingMessageId,
            ]);

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
}

