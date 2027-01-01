<?php

namespace ControleOnline\Service\Asaas;

use ControleOnline\Entity\Config;
use ControleOnline\Entity\People;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Client;

/**
 * Money in and out of the company's own Asaas account (api-platform-integration#599). Multi-company: every call
 * uses the "asaas-key" config of the company passed in, never a key of another company.
 * Read-only except payBill(), which only runs from an explicit action of a person (never from a job).
 */
class AsaasFinanceService
{
    private const ENTRY_POINT = 'https://api.asaas.com/v3/';

    /** @var array<int, Client> one client per company */
    private array $clients = [];

    public function __construct(
        private EntityManagerInterface $manager,
        private ?\Closure $clientFactory = null,
    ) {}

    public function hasKey(People $company): bool
    {
        return $this->apiKey($company) !== null;
    }

    public function balance(People $company): float
    {
        return (float) ($this->get($company, 'finance/balance')['balance'] ?? 0);
    }

    /** Account statement: every credit and debit between the dates (Y-m-d). */
    public function statement(People $company, string $from, string $to): array
    {
        return $this->paged($company, 'financialTransactions', ['startDate' => $from, 'finishDate' => $to]);
    }

    /** Bill payments registered in Asaas (scheduled, paid, failed). */
    public function bills(People $company): array
    {
        return $this->paged($company, 'bill', []);
    }

    /** Reads a barcode / digitable line: amount, due date and beneficiary, without paying. */
    public function simulateBill(People $company, string $identificationField): array
    {
        return $this->request($company, 'POST', 'bill/simulate', ['identificationField' => self::digits($identificationField)]);
    }

    /** Pays a bill. Only from a person's confirmation in the screen, for that one bill. */
    public function payBill(People $company, string $identificationField, ?string $scheduleDate = null, ?string $description = null): array
    {
        return $this->request($company, 'POST', 'bill', array_filter([
            'identificationField' => self::digits($identificationField),
            'scheduleDate' => $scheduleDate,
            'description' => $description,
        ], static fn ($value) => $value !== null && $value !== ''));
    }

    /** Same bill seen in more than one bank (DDA in each): the barcode digits are the reconciliation key. */
    public static function billKey(?string $identificationField): ?string
    {
        $digits = self::digits((string) $identificationField);

        return $digits === '' ? null : $digits;
    }

    private static function digits(string $value): string
    {
        return (string) preg_replace('/\D+/', '', $value);
    }

    private function paged(People $company, string $path, array $query): array
    {
        $rows = [];
        $offset = 0;
        do {
            $page = $this->get($company, $path, $query + ['offset' => $offset, 'limit' => 100]);
            $data = (array) ($page['data'] ?? []);
            array_push($rows, ...$data);
            $offset += 100;
        } while (($page['hasMore'] ?? false) && $offset < 10000);

        return $rows;
    }

    private function get(People $company, string $path, array $query = []): array
    {
        return $this->request($company, 'GET', $path, null, $query);
    }

    private function request(People $company, string $method, string $path, ?array $body = null, array $query = []): array
    {
        $options = [];
        if ($query !== []) {
            $options['query'] = $query;
        }
        if ($body !== null) {
            $options['json'] = $body;
        }
        $response = $this->client($company)->request($method, $path, $options);

        return (array) json_decode((string) $response->getBody(), true);
    }

    private function client(People $company): Client
    {
        $id = (int) $company->getId();
        if (isset($this->clients[$id])) {
            return $this->clients[$id];
        }
        $key = $this->apiKey($company);
        if ($key === null) {
            throw new \RuntimeException('A empresa não tem a chave do Asaas (config asaas-key).');
        }
        $options = [
            'base_uri' => self::ENTRY_POINT,
            'timeout' => 30,
            'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/json', 'access_token' => $key],
        ];

        return $this->clients[$id] = $this->clientFactory ? ($this->clientFactory)($options) : new Client($options);
    }

    private function apiKey(People $company): ?string
    {
        $config = $this->manager->getRepository(Config::class)->findOneBy(['people' => $company, 'configKey' => 'asaas-key']);
        $value = $config instanceof Config ? trim((string) $config->getConfigValue()) : '';

        return $value !== '' ? $value : null;
    }
}
