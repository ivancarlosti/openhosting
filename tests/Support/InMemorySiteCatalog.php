<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Support;

use OpenHosting\Site\SiteCatalog;
use OpenHosting\Site\SiteSummary;

/**
 * In-memory `sites` table for the panel tests: the same contract as
 * `SiteRepository`, without MariaDB and without a container.
 *
 * The panel only reads sites (the CLI writes them), so this fake is the whole
 * read side plus the two helpers a test needs to set the scene: `put()` places
 * a row and `countForSiteUser()` is derived from the rows themselves, exactly
 * like the SQL `COUNT(*)`.
 */
final class InMemorySiteCatalog implements SiteCatalog
{
    /**
     * @var array<string, SiteSummary>
     */
    private array $sites = [];

    /**
     * @var array<int, array<string, true>>
     */
    private array $assignments = [];

    public function put(SiteSummary $site): void
    {
        $this->sites[$site->domain] = $site;
    }

    /**
     * A row as the CLI would have written it, with sensible defaults.
     */
    public function create(
        string $domain,
        string $siteUser,
        string $phpVersion = '8.3',
        string $rootDirectory = 'public',
        ?int $phpFpmPort = 9001,
        bool $http3 = true,
        string $status = SiteSummary::STATUS_ACTIVE,
        string $createdAt = '2026-05-15 10:00:00',
    ): SiteSummary {
        $site = new SiteSummary(
            domain: $domain,
            siteUser: $siteUser,
            phpVersion: $phpVersion,
            rootDirectory: $rootDirectory,
            phpFpmPort: $phpFpmPort,
            http3: $http3,
            status: $status,
            createdAt: $createdAt,
        );
        $this->put($site);

        return $site;
    }

    public function remove(string $domain): void
    {
        unset($this->sites[$domain]);
    }

    /**
     * @return list<SiteSummary>
     */
    public function all(): array
    {
        $sites = array_values($this->sites);
        usort($sites, static fn (SiteSummary $a, SiteSummary $b): int => strcmp($a->domain, $b->domain));

        return $sites;
    }

    public function find(string $domain): ?SiteSummary
    {
        return $this->sites[$domain] ?? null;
    }

    /**
     * @return list<SiteSummary>
     */
    public function allForUser(int $userId): array
    {
        return array_values(array_filter(
            $this->all(),
            fn (SiteSummary $site): bool => isset($this->assignments[$userId][$site->domain]),
        ));
    }

    public function canManage(int $userId, string $domain): bool
    {
        return isset($this->assignments[$userId][$domain]);
    }

    public function assignUser(int $userId, string $domain): void
    {
        if (isset($this->sites[$domain])) {
            $this->assignments[$userId][$domain] = true;
        }
    }

    public function unassignUser(int $userId, string $domain): void
    {
        unset($this->assignments[$userId][$domain]);
    }

    public function countForSiteUser(string $siteUser): int
    {
        return count(array_filter(
            $this->sites,
            static fn (SiteSummary $site): bool => $site->siteUser === $siteUser,
        ));
    }
}
