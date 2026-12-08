<?php

namespace App\Http\Controllers\Api;

use App\Models\Caregiver;
use App\Models\CaregiverSettings;
use App\Services\StarterLibrary;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class AuthController extends ApiController
{
    public function register(Request $request): JsonResponse
    {
        $this->logEvent('Auth', 'register called', [
            'email'  => $request->input('email'),
            'mobile' => $request->input('mobile_number'),
            'ip'     => $request->ip(),
        ]);

        $validator = Validator::make($request->all(), [
            'name'          => 'required|string|max:100',
            'pin'           => 'required|digits:4',
            'email'         => 'nullable|email|max:150|unique:caregivers,email',
            'mobile_number' => 'nullable|string|max:20|unique:caregivers,mobile_number',
            'device_id'     => 'nullable|string|max:255',
            'device_name'   => 'nullable|string|max:255',
            // 'independent' = a teenager using the app on their own.
            'account_type'  => 'nullable|in:caregiver,independent',
            'age'           => 'nullable|integer|min:1|max:120',
        ]);

        if ($validator->fails()) {
            $this->logWarn('Auth', 'register validation failed', [
                'errors' => $validator->errors()->all(),
            ]);
            return $this->errorResponse(
                'Validation failed: ' . implode(', ', $validator->errors()->all()),
                'VALIDATION_ERROR',
                422
            );
        }

        /* No email or mobile: this account will sign in with its name and
           PIN, so no other account without email may have the same name
           and PIN (one with email signs in with its email instead). */
        if (!$request->filled('email') && !$request->filled('mobile_number')
            && $this->byNameAndPin($request->input('name'), $request->input('pin'))
                ->contains(fn ($c) => empty($c->email) && empty($c->mobile_number))) {
            $this->logWarn('Auth', 'register name and PIN taken');
            return $this->errorResponse(
                'Someone already uses this name with this PIN. Choose another PIN, or add your email.',
                'NAME_PIN_TAKEN',
                422
            );
        }

        try {
            $independent = $request->input('account_type') === 'independent';
            $caregiver = DB::transaction(function () use ($request, $independent) {
                $caregiver = Caregiver::create([
                    'name'          => $request->input('name'),
                    'account_type'  => $independent ? 'independent' : 'caregiver',
                    'email'         => $request->input('email'),
                    'mobile_number' => $request->input('mobile_number'),
                    'pin'           => $request->input('pin'),
                    'device_id'     => $request->input('device_id'),
                    'device_name'   => $request->input('device_name'),
                    'is_active'     => true,
                ]);

                // Make a blank settings row.
                CaregiverSettings::create(['caregiver_id' => $caregiver->caregiver_id]);

                /* A teenager on their own is also the listener: one profile
                   for them, so moods, listening history and reading
                   settings work just as they do for a child. */
                if ($independent) {
                    $caregiver->childProfiles()->create([
                        'name' => $caregiver->name,
                        'age'  => (int) $request->input('age', 13),
                    ]);
                }
                return $caregiver;
            });

            // Starter books, so the library isn't empty. A failure here
            // must not undo the sign-up, so it's only logged.
            try {
                StarterLibrary::giveTo($caregiver->caregiver_id);
            } catch (\Throwable $e) {
                $this->logError('Auth', 'starter books failed', [
                    'caregiver_id' => $caregiver->caregiver_id,
                    'error'        => $e->getMessage(),
                ]);
            }

            $this->logEvent('Auth', 'register success', [
                'caregiver_id' => $caregiver->caregiver_id,
                'account_type' => $caregiver->account_type,
            ]);
            return $this->loginCaregiver($caregiver, $request);
        } catch (\Throwable $e) {
            $this->logError('Auth', 'register exception', [
                'error' => $e->getMessage(),
            ]);
            return $this->errorResponse('Could not register caregiver', 'REGISTER_FAILED', 500);
        }
    }

    public function loginWithPin(Request $request): JsonResponse
    {
        $this->logEvent('Auth', 'loginWithPin called', [
            'email'  => $request->input('email'),
            'mobile' => $request->input('mobile_number'),
            'ip'     => $request->ip(),
        ]);

        $validator = Validator::make($request->all(), [
            'pin'           => 'required|digits:4',
            'email'         => 'nullable|email',
            'mobile_number' => 'nullable|string|max:20',
            // An account made without email signs in with its name.
            'name'          => 'nullable|string|max:100',
            'device_id'     => 'nullable|string|max:255',
            'device_name'   => 'nullable|string|max:255',
            'fcm_token'     => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            $this->logWarn('Auth', 'login validation failed', [
                'errors' => $validator->errors()->all(),
            ]);
            return $this->errorResponse(
                'Validation failed: ' . implode(', ', $validator->errors()->all()),
                'VALIDATION_ERROR',
                422
            );
        }

        // Find caregiver by email, mobile, name, or fall back to demo mode.
        $query = Caregiver::query()->where('is_active', true);
        if ($request->filled('email')) {
            $query->where('email', $request->input('email'));
        } elseif ($request->filled('mobile_number')) {
            $query->where('mobile_number', $request->input('mobile_number'));
        } elseif ($request->filled('name')) {
            /* Name and PIN together pick the account (sign-up keeps that
               pair unique for accounts without email). */
            $matches = $this->byNameAndPin($request->input('name'), $request->input('pin'));
            // An account with email may share the name and PIN; it signs in
            // with its email, so the one without email is meant here.
            if ($matches->count() > 1) {
                $matches = $matches->filter(fn ($c) => empty($c->email) && empty($c->mobile_number))->values();
            }
            if ($matches->count() > 1) {
                $this->logWarn('Auth', 'login name and PIN match several accounts');
                return $this->errorResponse(
                    'More than one account has this name and PIN. Please sign in with your email.',
                    'NAME_AMBIGUOUS',
                    409
                );
            }
            if ($matches->isEmpty()) {
                $this->logWarn('Auth', 'login invalid credentials (name)');
                return $this->errorResponse('Invalid credentials', 'INVALID_CREDENTIALS', 401);
            }
            $this->logEvent('Auth', 'login success (name)', [
                'caregiver_id' => $matches->first()->caregiver_id,
            ]);
            return $this->loginCaregiver($matches->first(), $request);
        } else {
            // Demo mode only works if there's just one caregiver.
            if (Caregiver::where('is_active', true)->count() !== 1) {
                $this->logWarn('Auth', 'login missing identifier');
                return $this->errorResponse(
                    'Please provide email or mobile number',
                    'IDENTIFIER_REQUIRED',
                    422
                );
            }
        }

        $caregiver = $query->first();
        if (!$caregiver || !$caregiver->verifyPin($request->input('pin'))) {
            $this->logWarn('Auth', 'login invalid credentials', [
                'identifier_found' => (bool) $caregiver,
            ]);
            return $this->errorResponse('Invalid credentials', 'INVALID_CREDENTIALS', 401);
        }

        $this->logEvent('Auth', 'login success', [
            'caregiver_id' => $caregiver->caregiver_id,
        ]);
        return $this->loginCaregiver($caregiver, $request);
    }

    private function loginCaregiver(Caregiver $caregiver, Request $request): JsonResponse
    {
        $token = Str::random(64);

        $caregiver->session_token   = $token;
        $caregiver->session_expires = Carbon::now('Asia/Kuala_Lumpur')->addHours(24);
        $caregiver->last_login_at   = Carbon::now('Asia/Kuala_Lumpur');
        if ($request->filled('device_id')) {
            $caregiver->device_id = $request->input('device_id');
        }
        if ($request->filled('device_name')) {
            $caregiver->device_name = $request->input('device_name');
        }
        if ($request->filled('fcm_token')) {
            $caregiver->fcm_token = $request->input('fcm_token');
        }
        $caregiver->save();

        return $this->successResponse('Login successful', [
            'session_token'   => $token,
            'session_expires' => $caregiver->session_expires->format('Y-m-d H:i:s'),
            'caregiver' => [
                'caregiver_id'  => $caregiver->caregiver_id,
                'name'          => $caregiver->name,
                'account_type'  => $caregiver->account_type ?? 'caregiver',
                'email'         => $caregiver->email,
                'mobile_number' => $caregiver->mobile_number,
            ],
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $caregiver = $request->get('auth_caregiver');
        $this->logEvent('Auth', 'me called', [
            'caregiver_id' => $caregiver->caregiver_id,
        ]);
        return $this->successResponse('OK', [
            'caregiver_id'  => $caregiver->caregiver_id,
            'name'          => $caregiver->name,
            'account_type'  => $caregiver->account_type ?? 'caregiver',
            'email'         => $caregiver->email,
            'mobile_number' => $caregiver->mobile_number,
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $caregiver = $request->get('auth_caregiver');
        $this->logEvent('Auth', 'logout called', [
            'caregiver_id' => $caregiver->caregiver_id,
        ]);
        $caregiver->session_token   = null;
        $caregiver->session_expires = null;
        $caregiver->save();
        return $this->successResponse('Logged out');
    }

    public function verifyPin(Request $request): JsonResponse
    {
        $caregiver = $request->get('auth_caregiver');
        $this->logEvent('Auth', 'verifyPin called', [
            'caregiver_id' => $caregiver->caregiver_id,
        ]);
        $pin = (string) $request->input('pin');
        if (!preg_match('/^\d{4}$/', $pin)) {
            $this->logWarn('Auth', 'verifyPin bad format');
            return $this->errorResponse('PIN must be 4 digits', 'VALIDATION_ERROR', 422);
        }
        if (!$caregiver->verifyPin($pin)) {
            $this->logWarn('Auth', 'verifyPin mismatch', [
                'caregiver_id' => $caregiver->caregiver_id,
            ]);
            return $this->errorResponse('Invalid PIN', 'INVALID_PIN', 401);
        }
        return $this->successResponse('OK');
    }

    // Active accounts with this name (any letter case) whose PIN is [pin].
    private function byNameAndPin(?string $name, ?string $pin)
    {
        $name = trim((string) $name);
        if ($name === '' || $pin === null) {
            return collect();
        }
        return Caregiver::where('is_active', true)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->get()
            ->filter(fn (Caregiver $c) => $c->verifyPin($pin))
            ->values();
    }
}
