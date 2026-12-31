<?php

declare(strict_types=1);

namespace ControleOnline\Service\ApiCatalog;

/** LinkedIn endpoints (Controller\LinkedIn\LinkedInController). The panel keeps /integrations/linkedin. */
final class LinkedInApiCatalog extends CompanyApiCatalog
{
    protected const RESOURCE = 'LinkedIn';
    protected const KEYWORDS = 'rede social publicação post';

    public const BASE = '/marketing/linkedin';

    private const TEXT = ['text' => ['type' => 'string', 'minLength' => 1]];

    public function endpoints(): array
    {
        return [
            'GET ' . self::BASE . '/connection' => self::read('LinkedIn connection of the company (connected, member name, scopes, expiry).'),
            'GET ' . self::BASE . '/capabilities' => self::read('What the current LinkedIn connection can do, and its limitations (e.g. profile fields cannot be edited by API).'),
            'GET ' . self::BASE . '/profile' => self::read('Basic profile of the connected LinkedIn member (name, email, picture).'),
            'GET ' . self::BASE . '/organizations' => self::read('LinkedIn company pages the member administers. Needs the rw_organization_admin scope.'),
            'POST ' . self::BASE . '/posts' => self::write('Publishes a public text post on the connected member profile.', self::TEXT, ['text']),
            'POST ' . self::BASE . '/organization-posts' => self::write(
                'Publishes a public text post as a LinkedIn company page, from GET ' . self::BASE . '/organizations.',
                ['organization_urn' => ['type' => 'string', 'minLength' => 1, 'description' => 'urn:li:organization:{id} or numeric organization id']] + self::TEXT,
                ['organization_urn', 'text'],
            ),
        ];
    }
}
