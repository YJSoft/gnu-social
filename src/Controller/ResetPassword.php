<?php

declare(strict_types = 1);

namespace App\Controller;

use App\Core\Controller;
use App\Core\DB;
use App\Core\Form;
use App\Core\Log;
use App\Core\Mailer;
use App\Entity\LocalUser;
use App\Util\Common;
use App\Util\Exception\ClientException;
use App\Util\Exception\EmailNotFoundException;
use App\Util\Exception\NotFoundException;
use App\Util\Exception\NotImplementedException;
use App\Util\Exception\RedirectException;
use App\Util\Form\FormFields;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Constraints\NotBlank;
use SymfonyCasts\Bundle\ResetPassword\Controller\ResetPasswordControllerTrait;
use SymfonyCasts\Bundle\ResetPassword\Exception\ResetPasswordExceptionInterface;
use function App\Core\I18n\_m;

/**
 * Send password reset emails to users
 */
class ResetPassword extends Controller
{
    use ResetPasswordControllerTrait;

    private static function ensureEnabled(): void
    {
        if (!Mailer::isEnabled()) {
            throw new NotImplementedException;
        }
    }

    /**
     * Display & process form to request a password reset.
     */
    public function requestPasswordReset(Request $request)
    {
        self::ensureEnabled();
        $form = Form::create([
            ['email', EmailType::class, [
                'label'       => _m('Email'),
                'help'        => _m('Enter your email address and we will send you a link to reset your password.'),
                'label_attr'  => ['class' => 'section-form-label'],
                'constraints' => [new NotBlank(['message' => _m('Please enter an email')])],
            ]],
            ['password_reset_request', SubmitType::class, ['label' => _m('Send password reset email')]],
        ]);

        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $user = DB::findOneBy(LocalUser::class, ['outgoing_email' => $form->get('email')->getData()]);
                Mailer::sendPasswordReset($user);
            } catch (NotFoundException) {
                // Don't tell whether someone has an account, unless configured to do so
                if (Common::config('site', 'recovery_disclose')) {
                    throw new EmailNotFoundException;
                }
            } catch (ResetPasswordExceptionInterface $e) {
                Log::info("Not sending a password reset email: {$e->getReason()}");
            }
            throw new RedirectException('security_check_email');
        }

        return [
            '_template'    => 'reset_password/request.html.twig',
            'request_form' => $form->createView(),
        ];
    }

    /**
     * Confirmation page after a user has requested a password reset.
     */
    public function checkEmail()
    {
        self::ensureEnabled();
        return ['_template' => 'reset_password/check_email.html.twig'];
    }

    /**
     * Validates and process the reset URL that the user clicked in their email.
     */
    public function reset(Request $request, ?string $token = null)
    {
        self::ensureEnabled();
        if (!empty($token)) {
            // We store the token in session and remove it from the URL, to avoid the URL being
            // loaded in a browser and potentially leaking the token to 3rd party JavaScript.
            $this->storeTokenInSession($token);
            throw new RedirectException('security_reset_password');
        }

        $token = $this->getTokenFromSession();
        if (\is_null($token)) {
            throw new ClientException(_m('No reset password token found in the URL or in the session'));
        }

        try {
            $user = Mailer::validatePasswordResetToken($token);
        } catch (ResetPasswordExceptionInterface $e) {
            $this->cleanSessionAfterReset();
            throw new ClientException(_m('There was a problem validating your reset request - {reason}', ['{reason}' => $e->getReason()]), previous: $e);
        }

        // The token is valid; allow the user to change their password.
        $form = Form::create([
            FormFields::repeated_password(['attr' => ['autocomplete' => 'new-password']]),
            ['password_reset', SubmitType::class, ['label' => _m('Change password')]],
        ]);

        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            // A password reset token should be used only once, remove it.
            Mailer::removePasswordResetToken($token);
            $user->changePassword(null, $form->get('password')->getData(), override: true);
            // Following the link proves this is their address
            $user->setIsEmailVerified(true);
            DB::flush();

            // The session is cleaned up after the password has been changed.
            $this->cleanSessionAfterReset();
            throw new RedirectException('security_login');
        }

        return [
            '_template'  => 'reset_password/reset.html.twig',
            'reset_form' => $form->createView(),
        ];
    }
}
