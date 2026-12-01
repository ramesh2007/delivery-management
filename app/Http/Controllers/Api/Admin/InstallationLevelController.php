<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class InstallationLevelController extends Controller
{
    /**
     * Temporary constant locations data.
     */
    public const LOCATIONS = [
        [
            'id' => 1,
            'name' => 'Doha central',
            'location_id' => 1,
            'location_name' => 'Doha central',
            'city' => 'Doha',
        ],
        [
            'id' => 2,
            'name' => 'Al Wakrah Hall',
            'location_id' => 2,
            'location_name' => 'Al Wakrah Hall',
            'city' => 'Al Wakrah',
        ],
        [
            'id' => 3,
            'name' => 'Al Khor Zone',
            'location_id' => 3,
            'location_name' => 'Al Khor Zone',
            'city' => 'Al Khor',
        ],
    ];

    /**
     * Temporary constant technicians / team members data for admin.
     */
    public const TECHNICIANS = [
        [
            'id' => 1,
            'name' => 'Farshad',
            'technician_id' => 1,
            'technician_name' => 'Farshad',
            'role' => 'Technician',
        ],
        [
            'id' => 2,
            'name' => 'Naveed',
            'technician_id' => 2,
            'technician_name' => 'Naveed',
            'role' => 'Technician',
        ],
        [
            'id' => 3,
            'name' => 'Shambu',
            'technician_id' => 3,
            'technician_name' => 'Shambu',
            'role' => 'Technician',
        ],
        [
            'id' => 4,
            'name' => 'Irshad',
            'technician_id' => 4,
            'technician_name' => 'Irshad',
            'role' => 'Technician',
        ],
        [
            'id' => 5,
            'name' => 'Waseem',
            'technician_id' => 5,
            'technician_name' => 'Waseem',
            'role' => 'Technician',
        ],
        [
            'id' => 6,
            'name' => 'Minhal',
            'technician_id' => 6,
            'technician_name' => 'Minhal',
            'role' => 'Technician',
        ],
        [
            'id' => 7,
            'name' => 'Rizwan',
            'technician_id' => 7,
            'technician_name' => 'Rizwan',
            'role' => 'Technician',
        ],
    ];

    /**
     * Get temporary constant locations list.
     * Route: GET /api/admin/installation-level/locations
     * Route: GET /api/admin/installation/locations
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function locations(Request $request): JsonResponse
    {
        try {
            $locations = self::LOCATIONS;

            return response()->json([
                'status' => 'success',
                'message' => 'Locations retrieved successfully.',
                'count' => count($locations),
                'data' => $locations,
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to fetch locations: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Temporary location → technician mapping.
     */
    public const LOCATION_TECHNICIANS = [
        1 => [1, 2, 3], // Doha central → Farshad, Naveed, Shambu
        2 => [4, 5],    // Al Wakrah Hall → Irshad, Waseem
        3 => [6, 7],    // Al Khor Zone → Minhal, Rizwan
    ];

    /**
     * Get team / technicians with ID and name for admin.
     * Checks database for users with technician role; falls back to temporary constant data.
     * Route: GET /api/admin/installation-level/teams
     * Route: GET /api/admin/installation/teams
     * Route: GET /api/admin/installation-level/technicians
     *
     * @param Request $request
     * @return JsonResponse
     */


    public function team(Request $request): JsonResponse
    {
        try {
            // Pull/sync technician users from ERPNext if an ERP token is available
            $this->syncTechniciansFromErp($request);

            // Query database for users whose ERP-synced role includes Technician
            $dbTechnicians = User::with('roles')
                ->where(function ($query) {
                    $query->whereRaw('LOWER(role) = ?', ['technician'])
                        ->orWhereHas('roles', function ($q) {
                            $q->whereRaw('LOWER(name) = ?', ['technician']);
                        });
                })
                ->get()
                ->map(function (User $user) {
                    $roles = $user->roles->pluck('name')->values()->all();
                    if (empty($roles) && !empty($user->role)) {
                        $roles = [$user->role];
                    }

                    return [
                        'id' => $user->id,
                        'name' => $user->name,
                        'technician_id' => $user->id,
                        'technician_name' => $user->name,
                        'email' => $user->email,
                        'username' => $user->username,
                        'phone' => $user->phone,
                        'erpnext_user_id' => $user->erpnext_user_id,
                        'role' => 'Technician',
                        'roles' => $roles,
                    ];
                })
                ->values()
                ->all();

            // Get location from query parameter
            // Example:
            // /api/admin/installation-level/teams?location_id=1
            // /api/admin/installation-level/teams?LocationId=1
            $rawLoc = $request->query('location_id')
                ?? $request->query('LocationId');

            // If no location specified, return all technicians (DB/ERP first, fallback to constants)
            if ($rawLoc === null || $rawLoc === '') {
                $technicians = !empty($dbTechnicians) ? $dbTechnicians : self::TECHNICIANS;

                return response()->json([
                    'status' => 'success',
                    'message' => 'Team technicians retrieved successfully.',
                    'count' => count($technicians),
                    'data' => $technicians,
                ], 200);
            }

            $locationId = (int) $rawLoc;

            // Find location from temporary locations
            $location = collect(self::LOCATIONS)->first(function ($loc) use ($locationId, $rawLoc) {
                return (int) $loc['location_id'] === $locationId
                    || (int) $loc['id'] === $locationId
                    || strcasecmp($loc['name'], (string) $rawLoc) === 0;
            });

            if (!$location) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Location not found.',
                    'data' => [],
                ], 404);
            }

            $actualLocationId = (int) $location['location_id'];

            if (!empty($dbTechnicians)) {
                $technicians = $dbTechnicians;
            } else {
                // Fallback to temporary constant location mapping
                $technicianIds = self::LOCATION_TECHNICIANS[$actualLocationId] ?? [];
                $technicians = collect(self::TECHNICIANS)
                    ->whereIn('id', $technicianIds)
                    ->values()
                    ->all();
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Team technicians retrieved successfully.',
                'location' => [
                    'id' => $location['location_id'],
                    'name' => $location['location_name'],
                    'city' => $location['city'],
                ],
                'count' => count($technicians),
                'data' => $technicians,
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to fetch team technicians: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Pull users with the Technician role from ERPNext and sync them to local users/roles.
     */
    private function syncTechniciansFromErp(Request $request): void
    {
        try {
            $erpToken = $request->user()?->erpnext_token;

            if (empty($erpToken)) {
                $erpToken = User::whereNotNull('erpnext_token')
                    ->where('erpnext_token', '!=', '')
                    ->latest('erpnext_synced_at')
                    ->value('erpnext_token');
            }

            if (empty($erpToken)) {
                return;
            }

            $baseUrl = rtrim((string) config('services.erpnext.base_url', 'https://halamama.rakonex.cc'), '/');

            $response = Http::timeout(5)
                ->acceptJson()
                ->withHeaders([
                    'Authorization' => $erpToken,
                ])
                ->get($baseUrl . '/api/resource/User', [
                    'fields' => json_encode(['name', 'full_name', 'email', 'username', 'mobile_no', 'enabled']),
                    'filters' => json_encode([
                        ['Has Role', 'role', '=', 'Technician'],
                        ['User', 'enabled', '=', 1],
                    ]),
                    'limit_page_length' => 100,
                ]);

            if ($response->failed()) {
                Log::warning('ERPNext technician users sync failed', [
                    'status' => $response->status(),
                ]);
                return;
            }

            $erpUsers = $response->json('data');
            if (!is_array($erpUsers) || empty($erpUsers)) {
                return;
            }

            $technicianRole = Role::firstOrCreate(['name' => 'Technician']);

            foreach ($erpUsers as $erpUser) {
                $erpUserId = $erpUser['name'] ?? null;
                $email = $erpUser['email'] ?? (filter_var((string) $erpUserId, FILTER_VALIDATE_EMAIL) ? $erpUserId : null);
                $username = $erpUser['username'] ?? $erpUserId;
                $fullName = $erpUser['full_name'] ?? $username ?? $email;

                if (empty($erpUserId) && empty($email)) {
                    continue;
                }

                $user = User::where('erpnext_user_id', $erpUserId)
                    ->when($email, fn ($q) => $q->orWhere('email', $email))
                    ->when($username, fn ($q) => $q->orWhere('username', $username))
                    ->first();

                if (!$user) {
                    $user = User::create([
                        'name' => $fullName,
                        'email' => $email ?: ($username . '@erpnext.local'),
                        'username' => $username,
                        'phone' => $erpUser['mobile_no'] ?? null,
                        'password' => Hash::make(Str::random(24)),
                        'role' => 'Technician',
                        'status' => true,
                        'erpnext_user_id' => $erpUserId,
                        'erpnext_synced_at' => now(),
                    ]);
                } else {
                    $user->update([
                        'name' => $fullName ?: $user->name,
                        'phone' => $erpUser['mobile_no'] ?? $user->phone,
                        'erpnext_user_id' => $erpUserId ?: $user->erpnext_user_id,
                        'erpnext_synced_at' => now(),
                    ]);
                }

                $user->roles()->syncWithoutDetaching([$technicianRole->id]);
            }
        } catch (\Throwable $e) {
            Log::warning('ERPNext technician sync error: ' . $e->getMessage());
        }
    }


}
