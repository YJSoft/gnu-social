<?php

declare(strict_types = 1);

namespace App\Controller;

use App\Core\ActorLocalRoles;
use App\Core\Controller;
use App\Core\DB;
use App\Core\Event;
use App\Core\Form;
use function App\Core\I18n\_m;
use App\Core\Log;
use App\Core\Mailer;
use App\Core\Router;
use App\Entity\Actor;
use App\Entity\Feed;
use App\Entity\LocalUser;
use App\Util\Common;
use App\Util\Exception\ClientException;
use App\Util\Exception\DuplicateFoundException;
use App\Util\Exception\EmailException;
use App\Util\Exception\EmailTakenException;
use App\Util\Exception\NicknameEmptyException;
use App\Util\Exception\NicknameException;
use App\Util\Exception\NicknameInvalidException;
use App\Util\Exception\NicknameNotAllowedException;
use App\Util\Exception\NicknameTakenException;
use App\Util\Exception\NicknameTooLongException;
use App\Util\Exception\NotFoundException;
use App\Util\Exception\ServerException;
use App\Util\Form\FormFields;
use App\Util\Nickname;
use Component\Language\Entity\ActorLanguage;
use Component\Subscription\Entity\ActorSubscription;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use LogicException;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;
use Symfony\Component\Security\Http\Authentication\UserAuthenticatorInterface;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

class Security extends Controller
{
    /**
     * Log a user in
     */
    public function login(AuthenticationUtils $authenticationUtils)
    {
        // Skip if already logged in
        if ($this->getUser()) {
            return $this->redirectToRoute('root');
        }

        // get the login error if there is one
        $error = $authenticationUtils->getLastAuthenticationError();
        // last username entered by the user
        $last_login_id = $authenticationUtils->getLastUsername();

        return [
            '_template'     => 'security/login.html.twig',
            'last_login_id' => $last_login_id,
            'error'         => $error,
        ];
    }

    /**
     * @codeCoverageIgnore
     */
    public function logout()
    {
        throw new LogicException('This method can be blank - it will be intercepted by the logout key on your firewall.');
    }

    /**
     * Register a user, making sure the nickname is not reserved and
     * possibly sending a confirmation email
     *
     * @throws DuplicateFoundException
     * @throws EmailException
     * @throws EmailTakenException
     * @throws NicknameEmptyException
     * @throws NicknameException
     * @throws NicknameInvalidException
     * @throws NicknameNotAllowedException
     * @throws NicknameTakenException
     * @throws NicknameTooLongException
     * @throws ServerException
     */
    public function register(
        Request $request,
        UserPasswordHasherInterface $user_password_hasher,
        // \App\Core\Security $authenticator,
        // UserAuthenticatorInterface $user_authenticator,
    ): array|Response {
        // `site.closed: true`, or any `site.register_type` other than public, disables registration
        if (Common::config('site', 'closed') || Common::config('site', 'register_type') !== 'public') {
            throw new ClientException(_m('Registration is not open on this site.'), 403);
        }

        $form = Form::create(
            [
                ['nickname', TextType::class, [
                    'label'       => _m('Username'),
                    'help'        => _m('Your desired username (e.g., j0hnD03)'),
                    'constraints' => [
                        new NotBlank(message: _m('Please enter a username')),
                        new Length(
                            max: Nickname::MAX_LEN,
                            maxMessage: _m(['Your username must be at most # characters long'], ['count' => Nickname::MAX_LEN]),
                        ),
                    ],
                    'block_name'      => 'nickname',
                    'label_attr'      => ['class' => 'section-form-label'],
                    'invalid_message' => _m('Username not valid. Please provide a valid username.'),
                ]],
                ['email', EmailType::class, [
                    'label'           => _m('Email'),
                    'help'            => _m('Desired email for this account (e.g., john@provider.com)'),
                    'constraints'     => [new NotBlank(message: _m('Please enter an email'))],
                    'block_name'      => 'email',
                    'label_attr'      => ['class' => 'section-form-label'],
                    'invalid_message' => _m('Email not valid. Please provide a valid email.'),
                    'attr'            => ['autocomplete' => 'email'],
                ]],
                FormFields::repeated_password(['attr' => ['autocomplete' => 'new-password']]),
                ['register', SubmitType::class, ['label' => _m('Register')]]
            ],
            extra_data: ['_next' => Router::url('security_login')],
            form_options: ['block_prefix' => 'register']
        );

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid() && !\is_null($nickname = self::validateNewUser($form))) {
            $data             = $form->getData();
            $data['email']    = trim($data['email']);
            $data['password'] = $form->get('password')->getData();

            try {
                // This already checks if the nickname is being used
                $actor = Actor::create([
                    'nickname' => $nickname,
                    'is_local' => true,
                    'type'     => Actor::PERSON,
                    'roles'    => ActorLocalRoles::VISITOR | (Common::config('new_users', 'can_participate') ? ActorLocalRoles::PARTICIPANT : ActorLocalRoles::NONE),
                ]);
                $user = LocalUser::create([
                    'nickname'       => $nickname,
                    'outgoing_email' => $data['email'],
                    'incoming_email' => $data['email'],
                ]);
                $user->setPassword($user_password_hasher->hashPassword($user, $data['password']));
                DB::persistWithSameId(
                    $actor,
                    $user,
                    static function (int $id) use ($user) {
                        // Self subscription for the Home feed and alike
                        DB::persist(ActorSubscription::create(['subscriber_id' => $id, 'subscribed_id' => $id]));
                        Feed::createDefaultFeeds($id, $user);
                        DB::persist(ActorLanguage::create([
                            'actor_id'    => $id,
                            'language_id' => Common::currentLanguage()->getId(),
                            'ordering'    => 1,
                        ]));
                    },
                );

                Event::handle('SuccessfulLocalUserRegistration', [$actor, $user]);

                DB::flush();
                // @codeCoverageIgnoreStart
            } catch (UniqueConstraintViolationException $e) {
                // _something_ was duplicated, but since we already check if nickname is in use, we can't tell what went wrong
                $m = 'An error occurred while trying to register';
                Log::critical($m . " with nickname: '{$nickname}' and email '{$data['email']}'");
                throw new ServerException(_m($m), previous: $e);
            }
            // @codeCoverageIgnoreEnd

            // Generate a signed url and email it to the user
            if (Mailer::isEnabled()) {
                Mailer::sendEmailConfirmation($user);
            } else {
                $user->setIsEmailVerified(true);
                DB::flush();
            }

            return Form::forceRedirect($form, $request);
            // return $user_authenticator->authenticateUser($user, $authenticator, $request);
        }

        return [
            '_template'         => 'security/register.html.twig',
            'registration_form' => $form->createView(),
        ];
    }

    /**
     * Check that the nickname and the email can be used, adding the errors to the form otherwise
     *
     * @return ?string the nickname to use, if valid
     */
    private static function validateNewUser(FormInterface $form): ?string
    {
        $nickname = null;
        try {
            $nickname = Nickname::normalize($form->get('nickname')->getData(), check_already_used: false, which: Nickname::CHECK_LOCAL_USER, check_is_allowed: true);
            if (DB::count(LocalUser::class, ['nickname' => $nickname]) !== 0) {
                throw new NicknameTakenException;
            }
        } catch (NicknameException $e) {
            $form->get('nickname')->addError(new FormError($e->getMessage()));
        }
        try {
            $email = trim($form->get('email')->getData());
            if (filter_var($email, \FILTER_VALIDATE_EMAIL) === false) {
                throw new EmailException(_m('Invalid email entry, please use a valid email'));
            }
            if (DB::count(LocalUser::class, ['outgoing_email' => $email]) !== 0) {
                throw new EmailTakenException;
            }
        } catch (EmailException $e) {
            $form->get('email')->addError(new FormError($e->getMessage()));
        }
        return $form->isValid() ? $nickname : null;
    }

    /**
     * Where the link sent to the email of new users leads
     *
     * @throws ClientException
     */
    public function confirmEmail(Request $request, int $id): array
    {
        $user = LocalUser::getByPK($id);
        if (\is_null($user)) {
            throw new ClientException(_m('No such user.'), 404);
        }
        Mailer::confirmEmail($request, $user);
        return ['_template' => 'security/email_confirmed.html.twig'];
    }
}
