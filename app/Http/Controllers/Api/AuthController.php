<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OtpCode;
use App\Models\User;
use App\Services\OtpService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(protected OtpService $otpService) {}

    public function register(Request $request)
    {
        $request->merge([
            'phone' => $this->normalizePhone((string) $request->input('phone', '')),
        ]);

        $validated = $request->validate([
            'name'             => 'required|string|max:255',
            'phone'            => 'required|string|max:20|unique:users,phone',
            'password'         => 'required|string|min:6|confirmed',
            'location'         => 'nullable|string|max:500',
            'location_details' => 'nullable|string|max:500',
            'payment_info'     => 'nullable|string|max:255',
            'email'            => 'nullable|email|unique:users,email',
        ]);

        $location = $validated['location'] ?? $validated['location_details'] ?? null;

        // Single-library architecture: public signup always creates a borrower/customer.
        $user = User::create([
            'name'             => trim($validated['name']),
            'phone'            => $validated['phone'],
            'email'            => $validated['email'] ?? ($validated['phone'] . '@kitabi.local'),
            'password'         => Hash::make($validated['password']),
            'role'             => 'borrower',
            'location_details' => $location,
            'payment_info'     => $validated['payment_info'] ?? null,
        ]);

        $token = $user->createToken('mobile_token')->plainTextToken;

        return response()->json([
            'data' => [
                'token' => $token,
                'user'  => $this->formatUser($user),
            ],
        ], 201);
    }

    /**
     * Step 1 of OTP-verified customer registration:
     * validates input & dispatches a real 6-digit OTP persisted in `otp_codes`.
     */
    public function sendRegistrationOtp(Request $request)
    {
        $request->merge([
            'phone' => $this->normalizePhone((string) $request->input('phone', '')),
        ]);

        $validated = $request->validate([
            'name'     => 'required|string|max:255',
            'phone'    => 'required|string|max:20|unique:users,phone',
            'password' => 'required|string|min:6|confirmed',
        ]);

        $otpMeta = $this->otpService->issue(
            $validated['phone'],
            OtpCode::PURPOSE_REGISTER,
            $request->ip()
        );
        $isAr = app()->getLocale() === 'ar';

        return response()->json([
            'message' => $isAr
                ? 'تم إرسال رمز التحقق بنجاح.'
                : 'Verification code sent successfully.',
            'data' => [
                'expires_in'   => $otpMeta['expires_in'],
                'resend_after' => $otpMeta['resend_after'],
            ],
        ]);
    }

    /**
     * Step 2 of OTP-verified customer registration:
     * verifies the hashed 6-digit OTP (single-use + brute-force protected) and
     * creates the verified borrower account without returning a login token.
     */
    public function verifyRegistrationOtp(Request $request)
    {
        $request->merge([
            'phone' => $this->normalizePhone((string) $request->input('phone', '')),
            'otp'   => trim((string) $request->input('otp', '')),
        ]);

        $validated = $request->validate([
            'name'     => 'required|string|max:255',
            'phone'    => 'required|string|max:20|unique:users,phone',
            'password' => 'required|string|min:6|confirmed',
            'otp'      => 'required|digits:6',
        ]);

        $this->otpService->verifyAndConsumeRegistration(
            $validated['phone'],
            $validated['otp']
        );

        $user = User::create([
            'name'     => trim($validated['name']),
            'phone'    => $validated['phone'],
            'email'    => $validated['phone'] . '@kitabi.local',
            'password' => Hash::make($validated['password']),
            'role'     => 'borrower',
        ]);

        $isAr = app()->getLocale() === 'ar';

        return response()->json([
            'message' => $isAr
                ? 'تم إنشاء حسابك وتفعيل رقم الهاتف بنجاح.'
                : 'Account created and verified successfully.',
            'data' => [
                'user' => $this->formatUser($user),
            ],
        ], 201);
    }

    public function login(Request $request)
    {
        $request->merge([
            'phone' => $this->normalizePhone((string) $request->input('phone', '')),
        ]);

        $validated = $request->validate([
            'phone'    => 'required|string',
            'password' => 'required|string',
        ]);

        $user = User::where('phone', $validated['phone'])->first();

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            $msg = app()->getLocale() === 'ar'
                ? 'رقم الهاتف أو كلمة المرور غير صحيحة.'
                : 'Invalid mobile number or password.';
            return response()->json([
                'message' => $msg,
                'errors'  => ['phone' => [$msg]],
            ], 401);
        }

        $token = $user->createToken('mobile_token')->plainTextToken;

        return response()->json([
            'data' => [
                'token' => $token,
                'user'  => $this->formatUser($user),
            ],
        ]);
    }

    /**
     * Step 1 of Forgot Password: sends a real 6-digit OTP to an existing user.
     */
    public function forgotPassword(Request $request)
    {
        $request->merge([
            'phone' => $this->normalizePhone((string) $request->input('phone', '')),
        ]);

        $validated = $request->validate([
            'phone' => 'required|string|max:20',
        ]);

        $user = User::where('phone', $validated['phone'])->first();
        if (! $user) {
            $msg = app()->getLocale() === 'ar'
                ? 'لا يوجد حساب مسجّل بهذا الرقم.'
                : 'No account is registered with this mobile number.';
            throw ValidationException::withMessages(['phone' => [$msg]]);
        }

        $otpMeta = $this->otpService->issue(
            $validated['phone'],
            OtpCode::PURPOSE_PASSWORD_RESET,
            $request->ip()
        );
        $isAr = app()->getLocale() === 'ar';

        return response()->json([
            'message' => $isAr
                ? 'تم إرسال رمز التحقق بنجاح.'
                : 'Verification code sent successfully.',
            'data' => [
                'expires_in'   => $otpMeta['expires_in'],
                'resend_after' => $otpMeta['resend_after'],
            ],
        ]);
    }

    /**
     * Step 2 of Forgot Password: verifies the hashed 6-digit OTP and issues
     * a single-use cryptographic reset_token (stored hashed in DB).
     */
    public function verifyOtp(Request $request)
    {
        $request->merge([
            'phone' => $this->normalizePhone((string) $request->input('phone', '')),
            'otp'   => trim((string) $request->input('otp', '')),
        ]);

        $validated = $request->validate([
            'phone' => 'required|string|max:20',
            'otp'   => 'required|digits:6',
        ]);

        $resetToken = $this->otpService->verifyPasswordResetOtp(
            $validated['phone'],
            $validated['otp']
        );

        $isAr = app()->getLocale() === 'ar';

        return response()->json([
            'message' => $isAr ? 'تم التحقق من الرمز بنجاح.' : 'OTP verified successfully.',
            'data'    => [
                'reset_token' => $resetToken,
            ],
        ]);
    }

    /**
     * Step 3 of Forgot Password: strictly verifies OTP + mandatory reset_token,
     * updates the password, revokes all active tokens, and consumes the OTP.
     */
    public function resetPassword(Request $request)
    {
        $request->merge([
            'phone'       => $this->normalizePhone((string) $request->input('phone', '')),
            'otp'         => trim((string) $request->input('otp', '')),
            'reset_token' => trim((string) $request->input('reset_token', '')),
        ]);

        $validated = $request->validate([
            'phone'       => 'required|string|max:20',
            'otp'         => 'required|digits:6',
            'reset_token' => 'required|string|min:32|max:128',
            'password'    => 'required|string|min:6|confirmed',
        ]);

        $user = User::where('phone', $validated['phone'])->first();
        if (! $user) {
            $msg = app()->getLocale() === 'ar'
                ? 'لا يوجد حساب مسجّل بهذا الرقم.'
                : 'No account is registered with this mobile number.';
            throw ValidationException::withMessages(['phone' => [$msg]]);
        }

        $this->otpService->consumePasswordReset(
            $validated['phone'],
            $validated['otp'],
            $validated['reset_token']
        );

        $user->update([
            'password' => Hash::make($validated['password']),
        ]);
        $user->tokens()->delete();

        $isAr = app()->getLocale() === 'ar';

        return response()->json([
            'message' => $isAr
                ? 'تم تحديث كلمة المرور بنجاح.'
                : 'Password updated successfully.',
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json([
            'message' => 'Logged out successfully.',
        ]);
    }

    public function user(Request $request)
    {
        return response()->json([
            'data' => $this->formatUser($request->user()),
        ]);
    }

    public function updateProfile(Request $request)
    {
        $user = $request->user();

        $validated = $request->validate([
            'name'                => 'sometimes|required|string|max:255',
            'location'            => 'sometimes|nullable|string|max:500',
            'location_details'    => 'sometimes|nullable|string|max:500',
            'payment_info'        => 'sometimes|nullable|string|max:255',
            'avatar_url'          => 'sometimes|nullable|string|max:500',
            'latitude'            => 'sometimes|nullable|numeric|between:-90,90',
            'longitude'           => 'sometimes|nullable|numeric|between:-180,180',
            'sham_cash_image_url' => 'sometimes|nullable|string|max:500',
            'sham_cash_image'     => 'sometimes|nullable|image|max:5120',
        ]);

        $updateData = [];
        if (array_key_exists('name', $validated)) {
            $updateData['name'] = trim($validated['name']);
        }
        if (array_key_exists('location', $validated)) {
            $updateData['location_details'] = $validated['location'];
        } elseif (array_key_exists('location_details', $validated)) {
            $updateData['location_details'] = $validated['location_details'];
        }
        if (array_key_exists('payment_info', $validated)) {
            $updateData['payment_info'] = $validated['payment_info'];
        }
        if (array_key_exists('avatar_url', $validated)) {
            $updateData['avatar_url'] = $validated['avatar_url'];
        }
        if (array_key_exists('latitude', $validated)) {
            $updateData['latitude'] = $validated['latitude'];
        }
        if (array_key_exists('longitude', $validated)) {
            $updateData['longitude'] = $validated['longitude'];
        }

        if ($request->hasFile('sham_cash_image')) {
            $this->deleteStoredMedia($user->sham_cash_image_url);
            $storedPath = $request->file('sham_cash_image')->store('sham_cash', 'public');
            $updateData['sham_cash_image_url'] = '/storage/' . $storedPath;
        } elseif (array_key_exists('sham_cash_image_url', $validated)) {
            $newUrl = $validated['sham_cash_image_url'];
            if ($newUrl === null || trim((string) $newUrl) === '') {
                $this->deleteStoredMedia($user->sham_cash_image_url);
                $updateData['sham_cash_image_url'] = null;
            } else {
                $updateData['sham_cash_image_url'] = trim((string) $newUrl);
            }
        }

        $user->update($updateData);

        return response()->json([
            'data' => $this->formatUser($user->fresh()),
        ]);
    }

    private function normalizePhone(string $phone): string
    {
        return preg_replace('/\s+/', '', trim($phone)) ?? trim($phone);
    }

    private function deleteStoredMedia(?string $url): void
    {
        if (! is_string($url) || ! str_starts_with($url, '/storage/')) {
            return;
        }
        $relative = substr($url, strlen('/storage/'));
        if ($relative !== '') {
            Storage::disk('public')->delete($relative);
        }
    }

    private function formatUser(User $user): array
    {
        return [
            'id'                  => $user->id,
            'name'                => $user->name,
            'phone'               => $user->phone,
            'role'                => $user->role,
            'location'            => $user->location_details,
            'latitude'            => $user->latitude,
            'longitude'           => $user->longitude,
            'payment_info'        => $user->payment_info,
            'wallet_balance'      => number_format((float) ($user->wallet_balance ?? 0), 2, '.', ''),
            'avatar_url'          => $user->avatar_url,
            'sham_cash_image_url' => $user->sham_cash_image_url,
            'created_at'          => optional($user->created_at)->toIso8601ZuluString(),
        ];
    }
}
