<?php

declare(strict_types=1);

namespace App\Modules\Platform;

use App\Modules\Platform\Capabilities\CapabilityRegistry;
use App\Modules\Platform\Capabilities\Edition;

/**
 * Where "ProjectSend" points, which is not the same address for both
 * editions.
 *
 * Each edition has its own front door — projectsend.org for the software
 * you run yourself, projectsend.cloud for the hosted service — and the
 * link belongs to whichever one the reader is actually using. It matters
 * beyond the About screen: the "Powered by ProjectSend" line at the foot
 * of every outgoing email and on every client-facing page is the one
 * place a recipient meets the product for the first time, and sending a
 * hosted customer's recipients to the self-hosting instructions is the
 * wrong door.
 *
 * The donation link is dropped on a managed installation for a simpler
 * reason: those customers are already paying for this. Asking again, on
 * the screen that thanks them for choosing it, reads as not having
 * noticed.
 *
 * Resolved here rather than in the config file so both readers get the
 * same answer — the Inertia shared props and the two mail footers, which
 * read `config('projectsend.links.website')` straight out of Blade.
 */
class OfficialLinks
{
    /**
     * The origin tag on the "Powered by ProjectSend" link. The link carries
     * `noreferrer`, so without it every visit it brings arrives looking like
     * somebody typed the address in.
     *
     * Constant on purpose, and the same on every installation: it says
     * "came from a Powered by line, on a page or in an email" and nothing
     * else. Never add anything that varies per installation, per user or
     * per page — not the host, not the site name, not the path.
     */
    private const POWERED_BY_TAG = [
        'utm_source' => 'projectsend-powered-by',
        'utm_medium' => 'referral',
    ];

    public function __construct(private readonly CapabilityRegistry $capabilities) {}

    /**
     * @return array{website: string, powered_by: string, source: string, discord: string, open_collective?: string}
     */
    public function toArray(): array
    {
        /** @var array<string, string> $links */
        $links = config('projectsend.links');

        $resolved = [
            'website' => $this->website(),
            // The client- and visitor-facing pages: public pages, sign-in
            // and the client portal. The mail footers ask for their own.
            'powered_by' => $this->poweredBy('public-page'),
            'source' => $links['source'] ?? '',
            'discord' => $links['discord'] ?? '',
        ];

        // Omitted rather than hidden by the page, so a surface added later
        // cannot ask a paying customer for a donation by forgetting to
        // check.
        if (! $this->managed()) {
            $resolved['open_collective'] = $links['open_collective'] ?? '';
        }

        return $resolved;
    }

    public function website(): string
    {
        /** @var array<string, string> $links */
        $links = config('projectsend.links');

        return $this->managed()
            ? ($links['website_cloud'] ?? $links['website'])
            : $links['website'];
    }

    /**
     * website(), tagged for the "Powered by ProjectSend" line. Only that
     * line: the About screen, the General settings page and the MCP user
     * agent keep the bare address.
     *
     * @param  'public-page'|'email'  $surface
     */
    public function poweredBy(string $surface): string
    {
        $website = $this->website();

        // The separator is passed rather than left to arg_separator.output,
        // which a server's php.ini can set to "&amp;" — and the mail footer
        // escapes it again.
        return $website.(str_contains($website, '?') ? '&' : '?').http_build_query(
            [...self::POWERED_BY_TAG, 'utm_campaign' => $surface],
            '',
            '&',
        );
    }

    private function managed(): bool
    {
        return $this->capabilities->edition() === Edition::Cloud;
    }
}
