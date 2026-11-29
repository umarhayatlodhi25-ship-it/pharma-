<?php

namespace App\Services;

use App\Models\User;
use DomainException;
use Illuminate\Support\Str;

class FirebaseIdentityService
{
    /**
     * Resolve a verified Firebase ID token payload to an existing active local User.
     * Prevents duplicate firebase_uid mappings and NEVER auto-provisions admin accounts.
     *
     * @return array{ok: bool, status: int, user?: User, message?: string}
     */
    public function resolveOrBindUser(array $claims): array
    {
        $uid = trim((string) ($claims['sub'] ?? ''));
        $email = strtolower(trim((string) ($claims['email'] ?? '')));

        if ($uid === '' || $email === '') {
            return [
                'ok' => false,
                'status' => 401,
                'message' => 'Firebase token is missing required identity claims.',
            ];
        }

        if (empty($claims['email_verified'])) {
            return [
                'ok' => false,
                'status' => 403,
                'message' => 'Email address must be verified with Google before signing in.',
            ];
        }

        // 1. Prefer direct lookup by already-linked Firebase UID
        $userByUid = User::where('firebase_uid', $uid)->first();
        if ($userByUid) {
            if (strtolower(trim($userByUid->email)) !== $email) {
                return [
                    'ok' => false,
                    'status' => 409,
                    'message' => 'Firebase identity does not match the linked local account email.',
                ];
            }

            return $this->validateLocalUserStatus($userByUid);
        }

        // 2. Fallback to verified email lookup on existing local users (never auto-provision)
        $userByEmail = User::where('email', $email)->first();
        if (!$userByEmail) {
            return [
                'ok' => false,
                'status' => 403,
                'message' => 'No active local account is registered for this email. Contact your administrator.',
            ];
        }

        $statusCheck = $this->validateLocalUserStatus($userByEmail);
        if (!$statusCheck['ok']) {
            return $statusCheck;
        }

        // 3. Prevent hijacking if local user is already linked to a different Firebase UID
        if (!empty($userByEmail->firebase_uid) && $userByEmail->firebase_uid !== $uid) {
            return [
                'ok' => false,
                'status' => 409,
                'message' => 'This local account is already linked to another Firebase identity.',
            ];
        }

        $userByEmail->firebase_uid = $uid;
        $userByEmail->firebase_linked_at = now();
        if (empty($userByEmail->uuid)) {
            $userByEmail->uuid = (string) Str::uuid();
        }
        $userByEmail->save();

        return [
            'ok' => true,
            'status' => 200,
            'user' => $userByEmail,
        ];
    }

    /**
     * Explicitly link a Firebase UID to a local user, preventing duplicate mappings.
     */
    public function linkUid(User $user, string $firebaseUid): User
    {
        $firebaseUid = trim($firebaseUid);
        if ($firebaseUid === '') {
            throw new DomainException('Firebase UID cannot be empty.');
        }

        $duplicate = User::withTrashed()
            ->where('firebase_uid', $firebaseUid)
            ->where('id', '!=', $user->id)
            ->exists();

        if ($duplicate) {
            throw new DomainException('Firebase UID is already mapped to another local user.');
        }

        if (!empty($user->firebase_uid) && $user->firebase_uid !== $firebaseUid) {
            throw new DomainException('User is already mapped to a different Firebase UID.');
        }

        $user->firebase_uid = $firebaseUid;
        $user->firebase_linked_at = now();
        if (empty($user->uuid)) {
            $user->uuid = (string) Str::uuid();
        }
        $user->save();

        return $user;
    }

    protected function validateLocalUserStatus(User $user): array
    {
        if (in_array($user->status, ['pending_approval', 'rejected', 'suspended'], true)) {
            return [
                'ok' => false,
                'status' => 403,
                'message' => 'Your account is not active. Please contact the administrator.',
            ];
        }

        return [
            'ok' => true,
            'status' => 200,
            'user' => $user,
        ];
    }
}

