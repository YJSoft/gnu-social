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

namespace Plugin\Streaming;

use App\Core\DB;
use App\Core\Event;
use App\Core\Form;
use function App\Core\I18n\_m;
use App\Core\Modules\Plugin;
use App\Entity\LocalUser;
use App\Util\Common;
use App\Util\Exception\RedirectException;
use App\Util\Formatting;
use Component\Notification\Entity\Notification;
use EventResult;
use Plugin\MastodonApi\Controller\Notifications;
use Plugin\Streaming\Util\Publisher;
use Plugin\Streaming\Util\Ticket;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\HttpFoundation\Request;

/**
 * Show what's new without having to reload, both in the pages and in the applications that use the API of Mastodon
 *
 * Requests can't be left open in PHP without using up all the workers, so a command (see Command\Serve) has all of the
 * connections, and Util\Publisher tells it about what changes
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
class Streaming extends Plugin
{
    public static function version(): string
    {
        return '1.0.0';
    }

    /**
     * Whether there's something to connect to
     */
    public static function isAvailable(): bool
    {
        return Common::config('streaming', 'enabled') && file_exists(Common::config('streaming', 'socket'));
    }

    public function onAppendToHead(Request $request, array &$result): EventResult
    {
        if (self::isAvailable()) {
            $user     = Common::user();
            $result[] = Formatting::twigRenderFile('streaming/head.html.twig', [
                'ticket'  => Ticket::create($user?->getId()),
                'live'    => $user?->getIsFeedLive() ?? true,
                'version' => filemtime(INSTALLDIR . '/public/assets/js/streaming.js'),
            ]);
        }
        return Event::next;
    }

    public function onPopulateSettingsTabs(Request $request, string $section, array &$tabs): EventResult
    {
        if ($section !== 'timeline' || !Common::config('streaming', 'enabled')) {
            return Event::next;
        }
        $user = Common::ensureLoggedIn();
        $form = Form::create([
            ['is_feed_live', ChoiceType::class, [
                'label'    => _m('When there are new notes'),
                'choices'  => [_m('Show them right away') => true, _m('Show a button with how many there are') => false],
                'data'     => $user->getIsFeedLive() ?? true,
                'expanded' => true,
                'help'     => _m('What you are reading stays in place in both cases'),
            ]],
            ['save_timeline', SubmitType::class, ['label' => _m('Save')]],
        ]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $user->setIsFeedLive($form->getData()['is_feed_live']);
            DB::flush();
            throw new RedirectException();
        }
        $tabs[] = [
            'title' => 'New notes',
            'desc'  => 'How they are shown without reloading',
            'id'    => 'settings-new-notes',
            'form'  => $form->createView(),
        ];
        return Event::next;
    }

    /**
     * Where the applications can connect to
     */
    public function onGetStreamingUrl(?string &$url): EventResult
    {
        if (self::isAvailable()) {
            $url = (Common::config('site', 'ssl') === 'never' ? 'ws://' : 'wss://') . Common::config('site', 'server');
            return Event::stop;
        }
        return Event::next;
    }

    /**
     * How many notifications $user hasn't seen. It doesn't include those about what's published by who they're subscribed to
     */
    public static function countUnseen(LocalUser $user): int
    {
        $qb = Notifications::query($user->getActor(), Notifications::TYPES)->select('COUNT(activity.id)');
        // It may have changed in another process
        $seen = DB::createQueryBuilder()->select('u.notifications_seen')->from(LocalUser::class, 'u')->where('u.id = :id')->setParameter('id', $user->getId())->getQuery()->getSingleScalarResult();
        $qb->andWhere('activity.id > :seen')->setParameter('seen', $seen ?? 0);
        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    public function onGetNavigationBadge(string $route, ?int &$count): EventResult
    {
        if ($route !== 'feed_notifications' || \is_null($user = Common::user())) {
            return Event::next;
        }
        $count = self::countUnseen($user);
        return Event::stop;
    }

    /**
     * @param int $actor_id who has seen all of them
     */
    public function onNotificationsSeen(int $actor_id): EventResult
    {
        $last = DB::createQueryBuilder()->select('MAX(n.activity_id)')->from(Notification::class, 'n')->where('n.target_id = :id')->setParameter('id', $actor_id)->getQuery()->getSingleScalarResult();
        $seen = DB::createQueryBuilder()->update(LocalUser::class, 'u')->set('u.notifications_seen', ':last')->where('u.id = :id AND (u.notifications_seen IS NULL OR u.notifications_seen < :last)')
            ->setParameter('id', $actor_id)->setParameter('last', (int) $last)->getQuery()->execute();
        if ($seen > 0) {
            Publisher::add(['type' => 'seen', 'target' => $actor_id]);
        }
        return Event::next;
    }
}
