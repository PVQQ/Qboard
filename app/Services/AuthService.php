<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\User;
use App\Services\Plugin\HookManager;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Support\Facades\Cache;

class AuthService
{
    private User $user;

    public function __construct(User $user)
    {
        $this->user = $user;
    }

    public function generateAuthData(): array
    {
        // Create a new Sanctum token with device info
        $token = $this->user->createToken(
            Str::random(20), // token name (device identifier)
            ['*'], // abilities
            now()->addYear() // expiration
        );
        // A password change ends all sessions, but it could not know of this one yet.
        if (User::whereKey($this->user->id)->value('password') !== $this->user->password) {
            $token->accessToken->delete();
            throw new ApiException(__('Incorrect email or password'), 400);
        }

        // Format token: remove ID prefix and add Bearer
        $tokenParts = explode('|', $token->plainTextToken);
        $formattedToken = 'Bearer ' . ($tokenParts[1] ?? $tokenParts[0]);

        // Runs for every way to sign in: password, mail link and quick login.
        HookManager::call('user.session.created', $this->user);

        return [
            'token' => $this->user->token,
            'auth_data' => $formattedToken,
            'is_admin' => $this->user->is_admin,
        ];
    }

    public function getSessions(): array
    {
        return $this->user->tokens()->get()->toArray();
    }

    public function removeSession(string $sessionId): bool
    {
        $this->user->tokens()->where('id', $sessionId)->delete();
        return true;
    }

    public function removeAllSessions(?int $exceptId = null): bool
    {
        $this->user->tokens()->when($exceptId, fn ($query) => $query->whereKeyNot($exceptId))->delete();
        return true;
    }

    /** A one-time code that signs the user in without a password. Changing the password cancels it. */
    public function createLoginCode(int $seconds): string
    {
        $code = Helper::guid();
        Cache::put(CacheKey::get('TEMP_TOKEN', $code), [
            'user_id' => $this->user->id,
            'password' => hash('sha256', (string) $this->user->password),
        ], $seconds);

        return $code;
    }

    public static function redeemLoginCode(string $code): ?User
    {
        $entry = Cache::pull(CacheKey::get('TEMP_TOKEN', $code));
        // Login plugins store just the user ID.
        $user = User::find(is_array($entry) ? $entry['user_id'] : $entry);
        if (!$user || $user->banned
            || (is_array($entry) && !hash_equals($entry['password'], hash('sha256', (string) $user->password)))) {
            return null;
        }

        return $user;
    }

    public static function findUserByBearerToken(string $bearerToken): ?User
    {
        $token = str_replace('Bearer ', '', $bearerToken);
        
        $accessToken = PersonalAccessToken::findToken($token);
        // findToken() also returns expired sessions.
        if (!$accessToken || $accessToken->expires_at?->isPast()) {
            return null;
        }

        $tokenable = $accessToken->tokenable;

        return $tokenable instanceof User && !$tokenable->banned ? $tokenable : null;
    }

    /**
     * 解密认证数据
     *
     * @param string $authorization
     * @return array|null 用户数据或null
     */
    public static function decryptAuthData(string $authorization): ?array
    {
        $user = self::findUserByBearerToken($authorization);
        
        if (!$user) {
            return null;
        }
        
        return [
            'id' => $user->id,
            'email' => $user->email,
            'is_admin' => (bool)$user->is_admin,
            'is_staff' => (bool)$user->is_staff
        ];
    }
}
