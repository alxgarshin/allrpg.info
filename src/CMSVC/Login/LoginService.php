<?php

declare(strict_types=1);

namespace App\CMSVC\Login;

use App\CMSVC\User\UserModel;
use Fraym\BaseObject\{BaseService, Controller};
use Fraym\Enum\{OperandEnum, PasswordHashVersion, ResponseErrorCodeEnum};
use Fraym\Helper\{AuthHelper, CMSVCHelper, CookieHelper, DataHelper, DateHelper, EmailHelper, LocaleHelper, ResponseHelper};
use Fraym\Service\AuthTokenService;

#[Controller(LoginController::class)]
class LoginService extends BaseService
{
    private const RESET_TOKEN_COOKIE = 'password_reset_token';

    private const RESET_TOKEN_TTL = 3600;

    private const REMIND_LIMIT_WINDOW = 3600;

    private const REMIND_LIMIT_PER_IP = 20;

    private const REMIND_LIMIT_PER_EMAIL = 3;

    public function remindPassword(string $em): void
    {
        $this->checkRemindLimit('ip|' . DataHelper::getRealIp(), self::REMIND_LIMIT_PER_IP);
        $this->checkRemindLimit('em|' . mb_strtolower($em), self::REMIND_LIMIT_PER_EMAIL);

        /** Email проверяется после отправки ответа: иначе по времени ответа видно, зарегистрирован ли адрес */
        register_shutdown_function(function () use ($em): void {
            /** После fastcgi_finish_request() поток FastCGI закрыт, и ошибки без своего файла пропадают */
            ini_set('error_log', INNER_PATH . 'var/log/error.log');

            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }

            $this->sendResetLink($em);
        });

        ResponseHelper::responseOneBlock('success', $this->LOCALE['messages']['reset_link_sent']);
    }

    public function rememberResetToken(string $resetToken): void
    {
        CookieHelper::batchSetCookie([self::RESET_TOKEN_COOKIE => $resetToken], time() + self::RESET_TOKEN_TTL);
    }

    public function findUserByResetToken(): ?array
    {
        $resetToken = CookieHelper::getCookie(self::RESET_TOKEN_COOKIE) ?? '';

        if (!preg_match('/^(\d+)\.(\d{10})\.([0-9a-f]{64})$/D', $resetToken, $tokenParts)) {
            return null;
        }

        [, $userId, $expiresAt, $signature] = $tokenParts;

        if ((int) $expiresAt <= DateHelper::getNow()) {
            return null;
        }

        $userData = DB->select('user', ['id' => $userId], true);

        return $userData && hash_equals($this->getResetSignature($userData, (int) $expiresAt), $signature) ? $userData : null;
    }

    public function saveNewPassword(string $newPassword, string $newPasswordRepeat): void
    {
        $LOCALE = $this->LOCALE['messages'];

        $userData = $this->findUserByResetToken();

        if (is_null($userData)) {
            ResponseHelper::response([['error', $LOCALE['reset_link_bad']]], ABSOLUTE_PATH . '/login/');
        }

        $this->checkNewPassword($newPassword, $newPasswordRepeat);

        DB->update('user', ['password_hashed' => AuthHelper::hashPassword($newPassword), 'hash_version' => PasswordHashVersion::FINAL_V2->value], ['id' => $userData['id']]);
        AuthTokenService::revokeAllRefreshTokens($userData['id']);
        AuthTokenService::clearAttempts((string) $userData['login']);
        CookieHelper::batchDeleteCookie([self::RESET_TOKEN_COOKIE]);

        ResponseHelper::response([['success', $LOCALE['password_changed']]], ABSOLUTE_PATH . '/login/');
    }

    private function checkNewPassword(string $newPassword, string $newPasswordRepeat): void
    {
        $LOCALE = $this->LOCALE['messages'];

        /** @var UserModel $userModel */
        $userModel = CMSVCHelper::getModel('user');
        $minLength = $userModel->password_hashed->getMinChar();
        $maxLength = $userModel->password_hashed->getMaxChar();
        $length = mb_strlen($newPassword);

        if ($length < $minLength || $length > $maxLength) {
            ResponseHelper::responseOneBlock('error', sprintf($LOCALE['password_wrong_length'], $minLength, $maxLength), ['new_password']);
        }

        if ($newPassword !== $newPasswordRepeat) {
            ResponseHelper::responseOneBlock('error', $LOCALE['passwords_do_not_match'], ['new_password_repeat']);
        }
    }

    private function sendResetLink(string $em): void
    {
        $LOCALE = $this->LOCALE['messages'];
        $LOCALE_GLOBAL = LocaleHelper::getLocale(['global']);

        $userData = $em === '' ? false : DB->select('user', ['em' => $em], true, ['id'], 1);

        /** MySQL находит и адреса с другой диакритикой (gmáil.com = gmail.com): письмо ушло бы на чужой домен */
        if (!$userData || mb_strtolower($userData['em']) !== mb_strtolower($em)) {
            return;
        }

        $expiresAt = DateHelper::getNow() + self::RESET_TOKEN_TTL;
        $resetToken = $userData['id'] . '.' . $expiresAt . '.' . $this->getResetSignature($userData, $expiresAt);
        $resetLink = ABSOLUTE_PATH . '/login/action=reset_password&reset_token=' . $resetToken;

        $subject = sprintf($LOCALE['reset_link_subject'], $LOCALE_GLOBAL['sitename']);
        $message = sprintf($LOCALE['reset_link_text'], $LOCALE_GLOBAL['sitename'], $resetLink, $resetLink);

        if (!EmailHelper::sendMail($LOCALE_GLOBAL['sitename'], $LOCALE_GLOBAL['admin_mail'], $em, $subject, $message, true)) {
            error_log('Password reset email was not sent. User id: ' . $userData['id']);
        }
    }

    /** В подпись входит хеш текущего пароля: после его смены ссылка перестаёт действовать */
    private function getResetSignature(array $userData, int $expiresAt): string
    {
        return hash_hmac(
            'sha256',
            implode('|', ['password_reset', $userData['id'], $expiresAt, $userData['em'], $userData['password_hashed']]),
            $_ENV['PROJECT_HASH_WORD'],
        );
    }

    private function checkRemindLimit(string $source, int $limit): void
    {
        $now = DateHelper::getNow();
        $senderId = 'password_reset|' . hash('sha256', $source);

        DB->delete('rate_limit', [['window_start', $now - self::REMIND_LIMIT_WINDOW, [OperandEnum::LESS_OR_EQUAL]]]);

        /** Счётчик увеличивает сама база: параллельные обращения не проскочат мимо него */
        DB->query(
            'INSERT INTO rate_limit (sender_id, requests_count, window_start) VALUES (:senderId, 1, :now)
            ON DUPLICATE KEY UPDATE requests_count = requests_count + 1',
            [
                ['senderId', $senderId],
                ['now', $now],
            ],
        );

        $usage = DB->select('rate_limit', ['sender_id' => $senderId], true);

        if ($usage && (int) $usage['requests_count'] > $limit) {
            header('Retry-After: ' . ((int) $usage['window_start'] + self::REMIND_LIMIT_WINDOW - $now));
            ResponseHelper::responseOneBlock('error', $this->LOCALE['messages']['too_many_remind_requests'], [], ResponseErrorCodeEnum::rateLimited);
        }
    }
}
