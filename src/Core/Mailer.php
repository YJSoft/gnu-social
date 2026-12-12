<?php

declare(strict_types = 1);

// {{{ License
// This file is part of GNU social - https://www.gnu.org/software/social
//
// GNU social is free software: you can redistribute it and/or modify
// it under the terms of the GNU Affero General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// GNU social is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU Affero General Public License for more details.
//
// You should have received a copy of the GNU Affero General Public License
// along with GNU social.  If not, see <http://www.gnu.org/licenses/>.
// }}}

namespace App\Core;

use InvalidArgumentException;
use Symfony\Component\HttpClient\Exception\ClientException as HTTPClientException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

namespace App\Core;

use App\Entity\LocalUser;
use App\Util\Common;
use App\Util\Exception\ClientException;
use App\Util\Formatting;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use function App\Core\I18n\_m;
use SymfonyCasts\Bundle\ResetPassword\Exception\ResetPasswordExceptionInterface;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;
use SymfonyCasts\Bundle\VerifyEmail\Exception\VerifyEmailExceptionInterface;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;

/**
 * Send emails to local users, if enabled with the `site.use_email` setting
 *
 * @category  Wrapper
 * @package   GNUsocial
 */
abstract class Mailer
{
    private static ?MailerInterface $mailer                      = null;
    private static ?VerifyEmailHelperInterface $verify_helper    = null;
    private static ?ResetPasswordHelperInterface $reset_helper   = null;

    public static function setHelpers(MailerInterface $mailer, VerifyEmailHelperInterface $verify_helper, ResetPasswordHelperInterface $reset_helper): void
    {
        self::$mailer        = $mailer;
        self::$verify_helper = $verify_helper;
        self::$reset_helper  = $reset_helper;
    }

    public static function isEnabled(): bool
    {
        return (bool) Common::config('site', 'use_email');
    }

    /**
     * Send the $template to $user, unless email is disabled or they don't have an address
     *
     * @return bool whether the email was handed over for delivery
     */
    public static function send(LocalUser $user, string $subject, string $template, array $vars = []): bool
    {
        if (!self::isEnabled() || empty($user->getOutgoingEmail())) {
            return false;
        }
        $site = Common::config('site', 'name');
        $html = Formatting::twigRenderFile($template, ['user' => $user, 'site_name' => $site, ...$vars]);
        try {
            self::$mailer->send(
                (new Email())
                    ->from(new Address(Common::config('site', 'email') ?: 'noreply@' . Common::config('site', 'server'), $site))
                    ->to($user->getOutgoingEmail())
                    ->subject($subject)
                    ->html($html)
                    ->text(trim(html_entity_decode(strip_tags($html), \ENT_QUOTES))),
            );
            return true;
        } catch (TransportExceptionInterface $e) {
            Log::error("Failed to send an email to user {$user->getId()}: {$e->getMessage()}");
            return false;
        }
    }

    /**
     * Ask $user to confirm that their email address is theirs
     */
    public static function sendEmailConfirmation(LocalUser $user): bool
    {
        $signature = self::$verify_helper->generateSignature('security_confirm_email', (string) $user->getId(), $user->getOutgoingEmail(), ['id' => $user->getId()]);
        return self::send($user, _m('Please confirm your email address'), 'security/confirmation_email.html.twig', ['signed_url' => $signature->getSignedUrl()]);
    }

    /**
     * @throws ClientException if the link isn't valid
     */
    public static function confirmEmail(Request $request, LocalUser $user): void
    {
        try {
            self::$verify_helper->validateEmailConfirmationFromRequest($request, (string) $user->getId(), $user->getOutgoingEmail() ?? '');
        } catch (VerifyEmailExceptionInterface $e) {
            throw new ClientException($e->getReason(), previous: $e);
        }
        $user->setIsEmailVerified(true);
        DB::flush();
    }

    /**
     * Send a link to reset the password of $user
     *
     * @throws ResetPasswordExceptionInterface if requested too often
     */
    public static function sendPasswordReset(LocalUser $user): bool
    {
        $token = self::$reset_helper->generateResetToken($user);
        return self::send($user, _m('Your password reset request'), 'reset_password/email.html.twig', [
            'reset_url' => Router::url('security_recover_password_token', ['token' => $token->getToken()], Router::ABSOLUTE_URL),
        ]);
    }

    /**
     * @throws ResetPasswordExceptionInterface
     */
    public static function validatePasswordResetToken(string $token): LocalUser
    {
        return self::$reset_helper->validateTokenAndFetchUser($token);
    }

    public static function removePasswordResetToken(string $token): void
    {
        self::$reset_helper->removeResetRequest($token);
    }
}
