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

namespace App\Util\Form;

use function App\Core\I18n\_m;
use App\Util\Common;
use Component\Language\Entity\Language;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Positive;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The settings in social.yaml that can be changed in the administration panel, by category. Others, such as
 * directories and keys, depend on how the server is set up, so they can only be changed in the file
 */
abstract class SiteSettings
{
    private const MEGABYTE = 1024 * 1024;

    /**
     * The key of each field is `section:setting`
     *
     * @return array<string, array{title: string, desc: string, fields: array<string, array{class-string, array<string, mixed>, ?CallbackTransformer}>}>
     */
    public static function categories(): array
    {
        $server_limit = (int) floor(Common::getPreferredPhpUploadLimit() / self::MEGABYTE);
        return [
            'general' => [
                'title'  => _m('General'),
                'desc'   => _m('Name, language and email of the site'),
                'fields' => [
                    'site:name'            => self::text(_m('Site name'), _m('Shown at the top of every page and in emails'), [new NotBlank(), new Length(max: 100)], required: true),
                    'site:language'        => self::choice(_m('Default language'), _m('For visitors, and for users who haven\'t picked one'), Language::getLanguageChoices()),
                    'site:detect_language' => self::checkbox(_m('Use the language of the visitor\'s browser'), _m('When it isn\'t available, the default language is used')),
                    'site:use_email'       => self::checkbox(_m('Send emails'), _m('Needed to confirm addresses, reset passwords and notify by email. The mail server is set in MAILER_DSN, in the .env.local file')),
                    'site:email'           => [EmailType::class, ['label' => _m('Sender of the emails'), 'required' => false, 'empty_data' => '', 'constraints' => [new Email()]], null],
                ],
            ],
            'access' => [
                'title'  => _m('Access and registration'),
                'desc'   => _m('Who can join, post and see the site'),
                'fields' => [
                    'site:closed'                      => self::checkbox(_m('Close registration'), _m('Nobody can create an account. Those that exist aren\'t affected')),
                    'new_users:can_participate'        => self::checkbox(_m('New users can post right away'), _m('Otherwise, they can only read until you approve them')),
                    'new_users:remote_can_participate' => self::checkbox(_m('People from other servers can interact right away'), _m('Otherwise, those we hadn\'t seen before have to be approved')),
                    'site:private'                     => self::checkbox(_m('Private site'), _m('Only users who have logged in can see it')),
                    'nickname:blacklisted'             => self::list(_m('Nicknames that can\'t be used'), _m('One per line')),
                    'password:min_length'              => self::integer(_m('Shortest password'), _m('In characters'), 4, 64),
                    'password:max_length'              => self::integer(_m('Longest password'), _m('In characters, at most 72'), 8, 72),
                    'site:recovery_disclose'           => self::checkbox(_m('Say so when there\'s no account with the given email'), _m('When resetting a password. This lets anyone check who has an account')),
                ],
            ],
            'posts' => [
                'title'  => _m('Posts'),
                'desc'   => _m('Length of the notes and what becomes a link'),
                'fields' => [
                    'site:text_limit'                    => self::integer(_m('Longest note'), _m('In characters'), 1, 1000000),
                    'posting:use_short_language_display' => self::checkbox(_m('Short language names in the composer'), _m('Such as en instead of English')),
                    'attachments:process_links'          => self::checkbox(_m('Process the links in notes'), _m('Needed for previews and for storing remote files')),
                    'linkify:bare_domains'               => self::checkbox(_m('Make links from addresses without http://'), _m('Such as example.org')),
                    'linkify:ipv4'                       => self::checkbox(_m('Make links from IPv4 addresses')),
                    'linkify:ipv6'                       => self::checkbox(_m('Make links from IPv6 addresses')),
                    'nofollow:external'                  => self::choice(_m('Links to other sites'), _m('Asking search engines not to follow them discourages spam'), [_m('Ask search engines not to follow them') => 'sometimes', _m('Let search engines follow them') => 'never']),
                ],
            ],
            'feeds' => [
                'title'  => _m('Feeds'),
                'desc'   => _m('How many notes are shown'),
                'fields' => [
                    'feeds:entries_per_page'         => self::integer(_m('Notes per page'), null, 1, 200),
                    'plugin_tree_notes:feed_replies' => self::integer(_m('Replies shown below each note'), _m('The rest can be seen in the conversation'), 0, 50),
                    'feeds:cached_replies'           => self::integer(_m('Replies kept in memory for each note'), _m('The rest are read from the database when needed'), 1, 1000),
                ],
            ],
            'attachments' => [
                'title'  => _m('Attachments'),
                'desc'   => _m('Size limits and allowed files'),
                'fields' => [
                    'attachments:file_quota'    => self::megabytes(_m('Largest file, in MB'), _m('The server accepts up to {limit} MB', ['limit' => $server_limit])),
                    'attachments:user_quota'    => self::megabytes(_m('Total for each user, in MB'), _m('Leave empty for no limit'), optional: true),
                    'attachments:monthly_quota' => self::megabytes(_m('Monthly total for each user, in MB'), _m('Leave empty for no limit'), optional: true),
                    'attachments:ext_blacklist' => self::list(_m('Forbidden file extensions'), _m('One per line, without the dot')),
                    'attachments:sanitize'      => self::checkbox(_m('Clean uploaded files'), _m('Converts images and videos again, which removes metadata such as the location, but may lower their quality')),
                ],
            ],
            'thumbnails' => [
                'title'  => _m('Thumbnails'),
                'desc'   => _m('Size of the images in feeds'),
                'fields' => [
                    'thumbnail:small'          => self::integer(_m('Small, in pixels'), null, 16, 4096),
                    'thumbnail:medium'         => self::integer(_m('Medium, in pixels'), null, 16, 4096),
                    'thumbnail:big'            => self::integer(_m('Big, in pixels'), null, 16, 8192),
                    'thumbnail:default_size'   => self::choice(_m('Size used in feeds'), null, [_m('Small') => 'small', _m('Medium') => 'medium', _m('Big') => 'big']),
                    'thumbnail:maximum_pixels' => self::integer(_m('Don\'t shrink images with fewer pixels than'), _m('Width times height. For instance, 640 by 400 is 256000'), 0, 100000000),
                    'thumbnail:smart_crop'     => self::checkbox(_m('Crop around the most interesting part'), _m('Otherwise, around the center')),
                ],
            ],
            'remote_media' => [
                'title'  => _m('Remote files'),
                'desc'   => _m('Images and videos from other servers'),
                'fields' => [
                    'plugin_store_remote_media:allowed_mimetypes' => [ChoiceType::class, [
                        'label'   => _m('What to download'), 'required' => false, 'multiple' => true, 'expanded' => true,
                        'choices' => [_m('Images') => 'image', _m('Videos') => 'video', _m('Audio') => 'audio'],
                    ], null],
                    'plugin_store_remote_media:max_file_size'   => self::megabytes(_m('Largest file to download, in MB')),
                    'plugin_store_remote_media:store_original'  => self::checkbox(_m('Keep the original files'), _m('Otherwise, only thumbnails are kept, which takes less space')),
                    'plugin_store_remote_media:smart_crop'      => self::checkbox(_m('Crop around the most interesting part'), _m('Otherwise, around the center')),
                    'plugin_store_remote_media:allowed_domains' => self::domains(_m('Only from these domains'), _m('One per line, as regular expressions. Leave empty to allow all')),
                    'plugin_store_remote_media:blocked_domains' => self::domains(_m('Never from these domains'), _m('One per line, as regular expressions')),
                ],
            ],
            'previews' => [
                'title'  => _m('Link previews'),
                'desc'   => _m('Title and image of the linked pages'),
                'fields' => [
                    'plugin_embed:store_thumbnails' => self::checkbox(_m('Download the images of the previews')),
                    'plugin_embed:max_file_size'    => self::megabytes(_m('Largest file to download, in MB')),
                    'plugin_embed:allowed_domains'  => self::domains(_m('Only from these domains'), _m('One per line, as regular expressions. Leave empty to allow all')),
                    'plugin_embed:blocked_domains'  => self::domains(_m('Never from these domains'), _m('One per line, as regular expressions')),
                ],
            ],
            'integrations' => [
                'title'  => _m('External services'),
                'desc'   => _m('Webhooks and access from other sites'),
                'fields' => [
                    'discovery:cors'               => self::checkbox(_m('Let scripts in other sites look up our users'), _m('Through WebFinger. Some web clients need it')),
                    'plugin_webhooks:method'       => self::choice(_m('How to call webhooks'), null, ['POST' => 'post', 'PUT' => 'put']),
                    'plugin_pinboard:token_length' => self::integer(_m('Length of the Pinboard API tokens'), _m('Only for new tokens'), 32, 256),
                ],
            ],
        ];
    }

    private static function text(string $label, ?string $help = null, array $constraints = [], bool $required = false): array
    {
        return [TextType::class, ['label' => $label, 'help' => $help, 'required' => $required, 'empty_data' => '', 'constraints' => $constraints], null];
    }

    private static function checkbox(string $label, ?string $help = null): array
    {
        return [CheckboxType::class, ['label' => $label, 'help' => $help, 'required' => false], null];
    }

    private static function integer(string $label, ?string $help, int $min, int $max): array
    {
        return [IntegerType::class, ['label' => $label, 'help' => $help, 'attr' => ['min' => $min, 'max' => $max], 'constraints' => [new NotBlank(), new Range(min: $min, max: $max)]], null];
    }

    private static function choice(string $label, ?string $help, array $choices): array
    {
        return [ChoiceType::class, ['label' => $label, 'help' => $help, 'choices' => $choices], null];
    }

    /**
     * A number of bytes, or null for no limit if it's optional
     */
    private static function megabytes(string $label, ?string $help = null, bool $optional = false): array
    {
        return [
            NumberType::class,
            [
                'label'       => $label, 'help' => $help, 'required' => !$optional, 'html5' => true, 'attr' => ['min' => '0.01', 'step' => '0.01'],
                'constraints' => [new Positive(), ...$optional ? [] : [new NotBlank()]],
            ],
            new CallbackTransformer(
                fn (mixed $bytes) => \is_int($bytes) ? round($bytes / self::MEGABYTE, 2) : null,
                fn (mixed $megabytes) => \is_null($megabytes) ? null : (int) round($megabytes * self::MEGABYTE),
            ),
        ];
    }

    private static function domains(string $label, string $help): array
    {
        return self::list($label, $help, [new Callback(function (array $domains, ExecutionContextInterface $context): void {
            foreach ($domains as $domain) {
                // Same as in Link::isAllowedDomain
                if (@preg_match('/' . str_replace('/', '\/', $domain) . '/i', '') === false) {
                    $context->addViolation(_m('"{domain}" isn\'t a valid regular expression', ['domain' => $domain]));
                }
            }
        })]);
    }

    /**
     * Text with one element in each line
     */
    private static function list(string $label, ?string $help, array $constraints = []): array
    {
        return [
            TextareaType::class,
            ['label' => $label, 'help' => $help, 'required' => false, 'attr' => ['rows' => 4], 'constraints' => $constraints],
            new CallbackTransformer(
                fn (?array $list) => implode("\n", $list ?? []),
                fn (?string $text) => array_values(array_unique(array_filter(array_map('trim', explode("\n", $text ?? '')), fn (string $line) => $line !== ''))),
            ),
        ];
    }
}
