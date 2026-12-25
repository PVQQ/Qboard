<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Services\AuthService;
use App\Services\Plugin\HookManager;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

class LoginService
{
    /**
     * 处理用户登录
     *
     * @param string $email 用户邮箱
     * @param string $password 用户密码
     * @return array [成功状态, 用户对象或错误信息]
     */
    public function login(string $email, string $password): array
    {
        $email = User::normalizeEmail($email);

        // 检查密码错误限制
        $limitKey = CacheKey::get('PASSWORD_ERROR_LIMIT', $email);
        if ((int) admin_setting('password_limit_enable', true)) {
            // Count the attempt before checking it. Otherwise guesses sent at the same moment all pass.
            $attempts = RateLimiter::hit($limitKey, 60 * (int) admin_setting('password_limit_expire', 60));
            if ($attempts > (int) admin_setting('password_limit_count', 5)) {
                return [
                    false,
                    [
                        429,
                        __('There are too many password errors, please try again after :minute minutes.', [
                            'minute' => admin_setting('password_limit_expire', 60)
                        ])
                    ]
                ];
            }
        }

        // 查找用户
        $user = User::byEmail($email)->first();
        if (!$user) {
            return [false, [400, __('Incorrect email or password')]];
        }

        // 验证密码
        $fits = static fn (User $user): bool => (bool) Helper::multiPasswordVerify(
            $user->password_algo,
            $user->password_salt,
            $password,
            $user->password
        );
        if (!$fits($user)) {
            return [false, [400, __('Incorrect email or password')]];
        }
        RateLimiter::clear($limitKey);

        // 检查账户状态
        if ($user->banned) {
            return [false, [400, __('Your account has been suspended')]];
        }

        // A reset can change the password after the check above. Then the new one stays, and the old one signs nobody in.
        $checked = $user->password;
        // Accounts imported from V2board can still have a fast hash such as MD5.
        $upgraded = $user->password_algo ? password_hash($password, PASSWORD_DEFAULT) : null;
        $user = DB::transaction(function () use ($user, $checked, $upgraded, $fits) {
            $user = User::lockForUpdate()->find($user->id);
            // Another device can also have replaced the old hash of the same password.
            if (!$user || ($user->password !== $checked && !$fits($user))) {
                return null;
            }
            if ($upgraded && $user->password_algo) {
                $user->password = $upgraded;
                $user->password_algo = null;
                $user->password_salt = null;
            }
            // 更新最后登录时间
            $user->last_login_at = time();
            $user->save();

            return $user;
        });
        if (!$user) {
            return [false, [400, __('Incorrect email or password')]];
        }

        HookManager::call('user.login.after', $user);
        return [true, $user];
    }

    /**
     * 处理密码重置
     *
     * @param string $email 用户邮箱
     * @param string $emailCode 邮箱验证码
     * @param string $password 新密码
     * @return array [成功状态, 结果或错误信息]
     */
    public function resetPassword(string $email, string $emailCode, string $password): array
    {
        $email = User::normalizeEmail($email);

        // 验证邮箱验证码
        $emailCodes = app(EmailCodeService::class);
        if ($emailCodes->tooManyFailures($email)) {
            return [false, [429, __('Reset failed, Please try again later')]];
        }
        if (!$emailCodes->check($email, $emailCode)) {
            return [false, [400, __('Incorrect email verification code')]];
        }

        // 查找用户
        $user = User::byEmail($email)->first();
        if (!$user) {
            return [false, [400, __('This email is not registered in the system')]];
        }

        // 更新密码
        $user->password = password_hash($password, PASSWORD_DEFAULT);
        $user->password_algo = NULL;
        $user->password_salt = NULL;

        if (!$user->save()) {
            return [false, [500, __('Reset failed')]];
        }

        // Whoever knew the old password must not stay signed in.
        (new AuthService($user))->removeAllSessions();

        HookManager::call('user.password.reset.after', $user);

        // 清除邮箱验证码
        $emailCodes->forget($email);

        return [true, true];
    }


    /**
     * 生成临时登录令牌和快速登录URL
     *
     * @param User $user 用户对象
     * @param string $redirect 重定向路径
     * @return string|null 快速登录URL
     */
    public function generateQuickLoginUrl(User $user, ?string $redirect = null): ?string
    {
        if (!$user || !$user->exists) {
            return null;
        }

        $code = (new AuthService($user))->createLoginCode(60);

        $redirect = $redirect ?: 'dashboard';
        $loginRedirect = '/#/login?verify=' . $code . '&redirect=' . rawurlencode($redirect);

        if (admin_setting('app_url')) {
            $url = admin_setting('app_url') . $loginRedirect;
        } else {
            $url = url($loginRedirect);
        }

        return $url;
    }
}