<?php

namespace ControleOnline\Service\MercadoLivre;

use ControleOnline\Entity\File;
use ControleOnline\Entity\Order;
use ControleOnline\Entity\People;
use ControleOnline\Service\Client\MercadoLivreClient;
use ControleOnline\Service\ConfigService;
use ControleOnline\Service\FileService;
use ControleOnline\Service\MercadoLivreService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Local copy of the Mercado Livre labels (shipping_label_cache), so the panel and the batch print do not
 * wait for Mercado Livre. A queued job and the shipment webhook download the label of every shipment that
 * is ready to print (PDF, and ZPL when the company prints on a thermal printer), respecting the DANFE option.
 * The files are People files in the context shipping_label_cache; the company keeps an index
 * shipment → orders, files and signature. Labels leave when the shipment is shipped, delivered, cancelled or
 * not delivered, and a daily cleanup removes what is older than the retention (default 15 days).
 */
class MercadoLivreLabelCacheService
{
    public const CONTEXT = 'shipping_label_cache';
    public const INDEX_KEY = 'MercadoLivreLabelCache';
    public const CONFIG_ENABLED = 'mercadolivre-label-cache-enabled';
    public const CONFIG_ZPL = 'mercadolivre-label-cache-zpl';
    public const CONFIG_DAYS = 'mercadolivre-label-cache-days';
    public const DEFAULT_DAYS = 15;
    private const FINAL_STATUSES = ['shipped', 'delivered', 'cancelled', 'not_delivered'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MercadoLivreClient $mercadoLivreClient,
        private readonly FileService $fileService,
        private readonly ConfigService $configService,
    ) {}

    public function isEnabled(People $provider): bool
    {
        $value = $this->readConfig($provider, self::CONFIG_ENABLED);

        // On unless the company turned it off.
        return $value === '' || in_array($value, ['1', 'true', 'yes', 'on'], true);
    }

    public function wantsZpl(People $provider): bool
    {
        return in_array($this->readConfig($provider, self::CONFIG_ZPL), ['1', 'true', 'yes', 'on'], true);
    }

    public function retentionDays(People $provider): int
    {
        $days = (int) $this->readConfig($provider, self::CONFIG_DAYS);

        return $days > 0 ? min($days, 90) : self::DEFAULT_DAYS;
    }

    /**
     * Downloads the missing or changed labels of the printable shipments and drops the ones whose shipment
     * is no longer pending.
     *
     * @param list<array{order: Order, orders: list<Order>, shipment: array}> $printable
     * @return array{cached: int, downloaded: int, failed: int, removed: int}
     */
    public function refresh(People $provider, array $printable, ?int $deadline = null): array
    {
        $result = ['cached' => 0, 'downloaded' => 0, 'failed' => 0, 'removed' => 0];
        if (!$this->isEnabled($provider)) {
            $result['removed'] = $this->cleanup($provider, false, []);

            return $result;
        }

        $active = [];
        foreach ($printable as $entry) {
            $shipmentId = (string) ($entry['shipment']['id'] ?? '');
            if ($shipmentId === '') {
                continue;
            }
            $active[] = $shipmentId;
            if ($deadline !== null && time() > $deadline) {
                continue;
            }
            foreach ($this->formats($provider) as $format) {
                $state = $this->ensure($provider, $entry, $format);
                $result[$state]++;
            }
        }

        $result['removed'] = $this->cleanup($provider, false, $active);

        return $result;
    }

    /**
     * Label of one shipment from the cache, downloading it when missing or changed.
     *
     * @return array{content: string, content_type: string, label_pages: ?int}|null
     */
    public function document(People $provider, array $entry, string $format = 'pdf', bool $download = true): ?array
    {
        if (!$this->isEnabled($provider)) {
            return null;
        }
        $shipmentId = (string) ($entry['shipment']['id'] ?? '');
        $cached = $this->validEntry($provider, $entry, $format);
        if ($cached === null && $download && $this->ensure($provider, $entry, $format) !== 'failed') {
            $cached = $this->validEntry($provider, $entry, $format);
        }
        if ($cached === null) {
            return null;
        }

        $file = $this->entityManager->getRepository(File::class)->find((int) $cached['file']);
        if (!$file instanceof File) {
            $this->forget($provider, $shipmentId, $format);

            return null;
        }

        return [
            'content' => $file->getContent(true),
            'content_type' => $format === 'zpl2' ? 'text/plain' : 'application/pdf',
            'label_pages' => $cached['label_pages'] ?? null,
        ];
    }

    /** @return array<string, bool> shipment id => label cached (PDF) */
    public function cachedShipments(People $provider): array
    {
        $cached = [];
        foreach ($this->index($provider) as $shipmentId => $item) {
            $cached[(string) $shipmentId] = !empty($item['files']['pdf']['file']);
        }

        return $cached;
    }

    /** Webhook of one shipment: caches it when printable, drops it when it left or was cancelled. */
    public function onShipmentChanged(People $provider, Order $order, array $shipment): void
    {
        $shipmentId = (string) ($shipment['id'] ?? '');
        if ($shipmentId === '' || !$this->isEnabled($provider)) {
            return;
        }
        if (in_array((string) ($shipment['status'] ?? ''), self::FINAL_STATUSES, true)) {
            // A parcel packed today keeps its label until the day ends: "Embalados" can print it again (CON-1814).
            if (!MercadoLivreShipmentSummary::leftToday($shipment, date('Y-m-d'))) {
                $this->drop($provider, $shipmentId);
            }

            return;
        }
        if (!MercadoLivreShipmentSummary::isPrintable($shipment)) {
            return;
        }
        $entry = ['order' => $order, 'orders' => [$order], 'shipment' => $shipment];
        foreach ($this->formats($provider) as $format) {
            $this->ensure($provider, $entry, $format);
        }
    }

    /**
     * Removes labels of shipments that left (shipped, delivered, cancelled, not delivered), labels older than
     * the retention and, with $orphans, files of the context no longer in the index.
     *
     * @param list<string>|null $active shipments still pending; the others are dropped when given
     */
    public function cleanup(People $provider, bool $orphans = false, ?array $active = null): int
    {
        $removed = 0;
        $limit = time() - $this->retentionDays($provider) * 86400;
        $activeSet = $active === null ? null : array_flip($active);
        foreach ($this->index($provider) as $shipmentId => $item) {
            $shipmentId = (string) $shipmentId;
            $cachedAt = strtotime((string) ($item['cached_at'] ?? '')) ?: 0;
            $left = $this->shipmentLeft($item);
            $notPending = $activeSet !== null && !isset($activeSet[$shipmentId]) && $left !== false;
            if ($left === true || $cachedAt < $limit || $notPending) {
                $removed += $this->drop($provider, $shipmentId);
            }
        }

        if ($orphans) {
            $known = [];
            foreach ($this->index($provider) as $item) {
                foreach ((array) ($item['files'] ?? []) as $file) {
                    $known[(int) ($file['file'] ?? 0)] = true;
                }
            }
            $ids = $this->entityManager->createQueryBuilder()
                ->select('f.id')
                ->from(File::class, 'f')
                ->andWhere('f.context = :context')
                ->andWhere('f.people = :people')
                ->setParameter('context', self::CONTEXT)
                ->setParameter('people', $provider)
                ->getQuery()
                ->getSingleColumnResult();
            foreach ($ids as $id) {
                if (!isset($known[(int) $id])) {
                    $removed += $this->removeFileById((int) $id);
                }
            }
        }

        return $removed;
    }

    /** @return 'cached'|'downloaded'|'failed' */
    private function ensure(People $provider, array $entry, string $format): string
    {
        if ($this->validEntry($provider, $entry, $format) !== null) {
            return 'cached';
        }

        $shipment = $entry['shipment'];
        $shipmentId = (string) ($shipment['id'] ?? '');
        $result = $this->mercadoLivreClient->getShipmentLabels([$shipmentId], $format, $provider);
        if (!is_array($result) || !isset($result['content']) || (string) $result['content'] === '') {
            return 'failed';
        }

        $content = (string) $result['content'];
        $withDanfe = !$this->isDanfeEnabled($provider) && !MercadoLivreShipmentSummary::isLabelOnlyShipment($shipment);
        if ($withDanfe && $format === 'zpl2') {
            $content = MercadoLivreShipmentSummary::firstZplLabel($content);
        }

        $orderIds = array_map(static fn (Order $order): int => (int) $order->getId(), $entry['orders'] ?? [$entry['order']]);
        $extension = $format === 'zpl2' ? 'zpl' : 'pdf';
        $file = $this->fileService->addFile(
            $provider,
            $content,
            self::CONTEXT,
            sprintf('ml-label-%s-order-%d.%s', $shipmentId, $orderIds[0] ?? 0, $extension),
            $extension === 'pdf' ? 'pdf' : 'text',
            $extension
        );

        $index = $this->index($provider);
        $previous = (int) ($index[$shipmentId]['files'][$format]['file'] ?? 0);
        $index[$shipmentId] = [
            'order_ids' => $orderIds,
            'status' => (string) ($shipment['status'] ?? ''),
            'cached_at' => $index[$shipmentId]['cached_at'] ?? date('Y-m-d H:i:s'),
            'files' => array_merge((array) ($index[$shipmentId]['files'] ?? []), [
                $format => [
                    'file' => $file->getId(),
                    'signature' => $this->signature($provider, $shipment, $format),
                    'label_pages' => $withDanfe && $format === 'pdf' ? 1 : null,
                    'downloaded_at' => date('Y-m-d H:i:s'),
                ],
            ]),
        ];
        $this->storeIndex($provider, $index);
        if ($previous > 0 && $previous !== (int) $file->getId()) {
            $this->removeFileById($previous);
        }

        return 'downloaded';
    }

    private function validEntry(People $provider, array $entry, string $format): ?array
    {
        $shipmentId = (string) ($entry['shipment']['id'] ?? '');
        $cached = $this->index($provider)[$shipmentId]['files'][$format] ?? null;
        if (!is_array($cached) || empty($cached['file'])) {
            return null;
        }

        return ($cached['signature'] ?? '') === $this->signature($provider, $entry['shipment'], $format) ? $cached : null;
    }

    /**
     * The label changes with the shipment status, the NF-e and the DANFE option; reprinting does not change it.
     * Leaving (shipped, delivered) does not change the label printed while ready to ship (CON-1814).
     */
    private function signature(People $provider, array $shipment, string $format): string
    {
        $status = (string) ($shipment['status'] ?? '');
        if (in_array($status, ['shipped', 'delivered', 'not_delivered'], true)) {
            $status = 'ready_to_ship';
        }

        return md5((string) json_encode([
            (string) ($shipment['id'] ?? ''),
            $status,
            (string) ($shipment['logistic_type'] ?? ''),
            (string) ($shipment['invoice_key'] ?? ''),
            $this->isDanfeEnabled($provider),
            $format,
        ]));
    }

    /**
     * True when the reference order shows the shipment left; null when the order is gone. A parcel packed today
     * counts as not gone until the day ends, so its label stays for a reprint (CON-1814).
     */
    private function shipmentLeft(array $item): ?bool
    {
        $orderId = (int) (($item['order_ids'] ?? [])[0] ?? 0);
        $order = $orderId > 0 ? $this->entityManager->getRepository(Order::class)->find($orderId) : null;
        if (!$order instanceof Order) {
            return null;
        }
        $shipment = MercadoLivreService::readOrderShipment($order);
        $status = (string) ($shipment['status'] ?? '');

        return in_array($status, self::FINAL_STATUSES, true) && !MercadoLivreShipmentSummary::leftToday($shipment, date('Y-m-d'));
    }

    private function drop(People $provider, string $shipmentId): int
    {
        $index = $this->index($provider);
        if (!isset($index[$shipmentId])) {
            return 0;
        }
        $removed = 0;
        foreach ((array) ($index[$shipmentId]['files'] ?? []) as $file) {
            $removed += $this->removeFileById((int) ($file['file'] ?? 0));
        }
        unset($index[$shipmentId]);
        $this->storeIndex($provider, $index);

        return max(1, $removed);
    }

    private function forget(People $provider, string $shipmentId, string $format): void
    {
        $index = $this->index($provider);
        unset($index[$shipmentId]['files'][$format]);
        if (empty($index[$shipmentId]['files'])) {
            unset($index[$shipmentId]);
        }
        $this->storeIndex($provider, $index);
    }

    private function removeFileById(int $fileId): int
    {
        if ($fileId <= 0) {
            return 0;
        }
        $file = $this->entityManager->getRepository(File::class)->find($fileId);
        if (!$file instanceof File) {
            return 0;
        }
        $this->fileService->removeFile($file);

        return 1;
    }

    /** @return list<string> */
    private function formats(People $provider): array
    {
        return $this->wantsZpl($provider) ? ['pdf', 'zpl2'] : ['pdf'];
    }

    /** @return array<string, array> */
    private function index(People $provider): array
    {
        $info = json_decode((string) json_encode($provider->getOtherInformations(true)), true);
        $index = is_array($info) ? ($info[self::INDEX_KEY] ?? []) : [];

        return is_array($index) ? $index : [];
    }

    private function storeIndex(People $provider, array $index): void
    {
        $provider->addOtherInformations(self::INDEX_KEY, (object) $index);
        $this->entityManager->persist($provider);
        $this->entityManager->flush();
    }

    private function isDanfeEnabled(People $provider): bool
    {
        return in_array($this->readConfig($provider, MercadoLivreService::LABEL_PRINT_DANFE_CONFIG), ['1', 'true', 'yes', 'on'], true);
    }

    private function readConfig(People $provider, string $key): string
    {
        return strtolower(trim((string) ($this->configService->getConfig($provider, $key) ?? ''), "\" \n"));
    }
}
