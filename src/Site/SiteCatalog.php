<?php

declare(strict_types=1);

namespace OpenHosting\Site;

/**
 * The read side of the `sites` table.
 *
 * `SiteRepository` is the MariaDB implementation; the panel tests use an
 * in-memory one. A controller only ever needs these three questions, which is
 * deliberate: the panel must not learn how to write a site row, because the
 * CLI owns provisioning and the row has to describe what the CLI did.
 */
interface SiteCatalog
{
    /**
     * @return list<SiteSummary> ordered by domain
     */
    public function all(): array;

    public function find(string $domain): ?SiteSummary;

    /**
     * Sites a panel `site-manager` is allowed to see. `admin` uses `all()`.
     *
     * @return list<SiteSummary> ordered by domain
     */
    public function allForUser(int $userId): array;

    public function canManage(int $userId, string $domain): bool;

    public function assignUser(int $userId, string $domain): void;

    public function unassignUser(int $userId, string $domain): void;

    /**
     * How many sites one Linux account owns; deleting that account would take
     * the other sites with it.
     */
    public function countForSiteUser(string $siteUser): int;
}
