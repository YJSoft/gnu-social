<?php

declare(strict_types = 1);

namespace App\Repository;

use App\Entity\ResetPasswordRequest;
use DateTime;
use DateTimeInterface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SymfonyCasts\Bundle\ResetPassword\Model\ResetPasswordRequestInterface;
use SymfonyCasts\Bundle\ResetPassword\Persistence\Repository\ResetPasswordRequestRepositoryTrait;
use SymfonyCasts\Bundle\ResetPassword\Persistence\ResetPasswordRequestRepositoryInterface;

/**
 * @method null|ResetPasswordRequest find($id, $lockMode = null, $lockVersion = null)
 * @method null|ResetPasswordRequest findOneBy(array $criteria, array $orderBy = null)
 * @method ResetPasswordRequest[]    findAll()
 * @method ResetPasswordRequest[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 *
 * @extends ServiceEntityRepository<ResetPasswordRequest>
 */
class ResetPasswordRequestRepository extends ServiceEntityRepository implements ResetPasswordRequestRepositoryInterface
{
    use ResetPasswordRequestRepositoryTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ResetPasswordRequest::class);
    }

    /**
     * @codeCoverageIgnore
     */
    public function createResetPasswordRequest(object $user, DateTimeInterface $expiresAt, string $selector, string $hashedToken): ResetPasswordRequestInterface
    {
        return new ResetPasswordRequest($user, $expiresAt, $selector, $hashedToken);
    }

    // The trait expects different names for the fields

    public function getUserIdentifier(object $user): string
    {
        return (string) $user->getId();
    }

    public function getMostRecentNonExpiredRequestDate(object $user): ?DateTimeInterface
    {
        $request = $this->findOneBy(['user_id' => $user->getId()], ['created' => 'DESC']);
        return \is_null($request) || $request->isExpired() ? null : $request->getRequestedAt();
    }

    public function removeResetPasswordRequest(ResetPasswordRequestInterface $resetPasswordRequest): void
    {
        $this->createQueryBuilder('t')->delete()->where('t.user_id = :user')->setParameter('user', $resetPasswordRequest->getUser()->getId())->getQuery()->execute();
    }

    public function removeExpiredResetPasswordRequests(): int
    {
        return $this->createQueryBuilder('t')->delete()->where('t.expires <= :time')->setParameter('time', new DateTime('-1 week'))->getQuery()->execute();
    }
}
