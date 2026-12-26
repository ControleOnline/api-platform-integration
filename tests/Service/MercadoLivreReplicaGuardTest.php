<?php

namespace ControleOnline\Integration\Tests\Service;

use ControleOnline\Service\MercadoLivre\MercadoLivreListingService as Listing;
use PHPUnit\Framework\TestCase;

/** A replica product is never published (api-platform-integration#422). */
class MercadoLivreReplicaGuardTest extends TestCase
{
    public function testReplicaIsDetected(): void
    {
        self::assertTrue(Listing::isReplica(['title' => 'Relógio Réplica Premium']));
        self::assertTrue(Listing::isReplica(['title' => 'Tenis replica primeira linha']));
        self::assertTrue(Listing::isReplica(['title' => 'Bolsa', 'attributes' => [['id' => 'MODEL', 'value_name' => 'Réplicas AAA']]]));
        self::assertTrue(Listing::isReplica(['title' => 'Bolsa', 'description' => ['plain_text' => 'Produto réplica.']]));
        self::assertFalse(Listing::isReplica(['title' => 'Chave catraca 40 peças']));
        self::assertFalse(Listing::isReplica(['title' => 'Replicador de sinal Wi-Fi']));
    }
}
