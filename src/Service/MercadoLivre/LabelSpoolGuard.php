<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\Device;
use ControleOnline\Entity\Spool;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The same label never enters the print queue twice (api-platform-integration#607). The pending spool of a label
 * request carries the key of its orders in the file name ("ml-labels:12,34" or "ml-labels:all"); while one is
 * waiting, being built or waiting for the printer, a request that shares any order with it gets that spool back
 * instead of a new one. Printed (spool removed) or failed ("error") lets it be asked again.
 */
class LabelSpoolGuard
{
    public const PREFIX = 'ml-labels:';
    private const ALL = 'all';
    // File.fileName is varchar(255) (api-platform-common). A longer list falls back to "all": conservative (it only
    // blocks while that spool is active on the printer) and never truncated, so no id loses its protection.
    public const MAX_LENGTH = 255;

    public function __construct(private readonly EntityManagerInterface $entityManager) {}

    /** @param list<int>|null $orderIds null = every pending label of the company */
    public static function key(?array $orderIds): string
    {
        if ($orderIds === null || $orderIds === []) {
            return self::PREFIX . self::ALL;
        }
        $ids = array_values(array_unique(array_map('intval', $orderIds)));
        sort($ids);

        $key = self::PREFIX . implode(',', $ids);

        return strlen($key) <= self::MAX_LENGTH ? $key : self::PREFIX . self::ALL;
    }

    /** Two requests overlap when either is "all" or they share an order. */
    public static function overlaps(string $keyA, string $keyB): bool
    {
        if (!str_starts_with($keyA, self::PREFIX) || !str_starts_with($keyB, self::PREFIX)) {
            return false;
        }
        $a = substr($keyA, strlen(self::PREFIX));
        $b = substr($keyB, strlen(self::PREFIX));
        if ($a === self::ALL || $b === self::ALL) {
            return true;
        }

        return array_intersect(explode(',', $a), explode(',', $b)) !== [];
    }

    /** Active spool of the printer (pending, being built or open — not "error") whose orders overlap the key. */
    public function findActive(string $printerDevice, string $key): ?Spool
    {
        $rows = $this->entityManager->createQueryBuilder()
            ->select('s', 'f')
            ->from(Spool::class, 's')
            ->join('s.device', 'd')
            ->join('s.status', 'st')
            ->join('s.file', 'f')
            ->andWhere('d.device = :device')
            ->andWhere('f.fileName LIKE :prefix')
            ->andWhere('st.realStatus IN (:active)')
            ->andWhere('st.status <> :error')
            ->setParameter('device', $printerDevice)
            ->setParameter('prefix', self::PREFIX . '%')
            ->setParameter('active', ['pending', 'open'])
            ->setParameter('error', 'error')
            ->orderBy('s.id', 'DESC')
            ->setMaxResults(50)
            ->getQuery()
            ->getResult();
        foreach ($rows as $spool) {
            if ($spool instanceof Spool && self::overlaps((string) $spool->getFile()?->getFileName(), $key)) {
                return $spool;
            }
        }

        return null;
    }

    public function mark(Spool $spool, string $key): void
    {
        $spool->getFile()?->setFileName($key);
        $this->entityManager->flush();
    }
}
