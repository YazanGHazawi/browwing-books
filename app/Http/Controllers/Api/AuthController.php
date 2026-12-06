<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(Request $request)
    {
        $validated = $request->validate([
            'name'             => 'required|string|max:255',
            'phone'            => 'required|string|max:20|unique:users,phone',
            'password'         => 'required|string|min:6|confirmed',
            'role'             => 'nullable|in:borrower,owner',
            'location'         => 'nullable|string|max:500',
            'location_details' => 'nullable|string|max:500',
            'payment_info'     => 'nullable|string|max:255',
            'email'            => 'nullable|email|unique:users,email',
        ]);

        $location = $validated['location'] ?? $validated['location_details'] ?? null;

        $user = User::create([
            'name'             => $validated['name'],
            'phone'            => $validated['phone'],
            'email'            => $validated['email'] ?? ($validated['phone'] . '@kitabi.local'),
            'password'         => Hash::make($validated['password']),
            'role'             => $validated['role'] ?? 'borrower',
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

    public function login(Request $request)
    {
        $validated = $request->validate([
            'phone'    => 'required|string',
            'password' => 'required|string',
        ]);

        $user = User::where('phone', $validated['phone'])->first();

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            throw ValidationException::withMessages([
                'phone' => ['Invalid credentials.'],
            ]);
        }

        $token = $user->createToken('mobile_token')->plainTextToken;

        return response()->json([
            'data' => [
                'token' => $token,
                'user'  => $this->formatUser($user),
            ],
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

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
            'name'             => 'sometimes|required|string|max:255',
            'location'         => 'sometimes|nullable|string|max:500',
            'location_details' => 'sometimes|nullable|string|max:500',
            'payment_info'     => 'sometimes|nullable|string|max:255',
            'avatar_url'       => 'sometimes|nullable|string|max:500',
        ]);

        $updateData = [];
        if (array_key_exists('name', $validated)) {
            $updateData['name'] = $validated['name'];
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

        $user->update($updateData);

        return response()->json([
            'data' => $this->formatUser($user->fresh()),
        ]);
    }

    private function formatUser(User $user): array
    {
        return [
            'id'           => $user->id,
            'name'         => $user->name,
            'phone'        => $user->phone,
            'role'         => $user->role,
            'location'     => $user->location_details,
            'payment_info' => $user->payment_info,
            'avatar_url'   => $user->avatar_url,
            'created_at'   => optional($user->created_at)->toIso8601ZuluString(),
        ];
    }
}