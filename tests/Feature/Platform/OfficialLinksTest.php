<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Platform\Capabilities\Edition;
use App\Modules\Platform\OfficialLinks;
use App\Modules\Platform\Settings\Setting;
use App\Modules\Platform\Settings\Settings;
use Inertia\Testing\AssertableInertia;

/**
 * Each edition has its own front door, and only one of them asks for
 * donations.
 */
beforeEach(function () {
    $this->admin = User::factory()->create();
});

function officialLinks(Edition $edition): array
{
    config()->set('projectsend.edition', $edition);
    app()->forgetInstance(App\Modules\Platform\Capabilities\CapabilityRegistry::class);

    return app(OfficialLinks::class)->toArray();
}

test('a self-hosted installation points at projectsend.org', function () {
    $links = officialLinks(Edition::Community);

    expect($links['website'])->toBe('https://www.projectsend.org/');
});

test('a managed installation points at projectsend.cloud', function () {
    $links = officialLinks(Edition::Cloud);

    expect($links['website'])->toBe('https://www.projectsend.cloud/');
});

// Omitted rather than hidden by the page: a surface added later cannot
// ask a paying customer for a donation by forgetting to check.
test('a managed installation offers no donation link at all', function () {
    expect(officialLinks(Edition::Cloud))->not->toHaveKey('open_collective')
        ->and(officialLinks(Edition::Community))->toHaveKey('open_collective');
});

test('the source and the community are the same for both', function () {
    $community = officialLinks(Edition::Community);
    $cloud = officialLinks(Edition::Cloud);

    expect($cloud['source'])->toBe($community['source'])
        ->and($cloud['discord'])->toBe($community['discord']);
});

test('the resolved links are what every page is handed', function () {
    config()->set('projectsend.edition', Edition::Cloud);
    app()->forgetInstance(App\Modules\Platform\Capabilities\CapabilityRegistry::class);

    $this->actingAs($this->admin)->get('/system/about')->assertInertia(
        fn (AssertableInertia $page) => $page
            ->where('links.website', 'https://www.projectsend.cloud/')
            ->missing('links.open_collective'),
    );
});

// The "Powered by ProjectSend" line at the foot of every outgoing message
// is where a recipient meets the product for the first time. Sending a
// hosted customer's recipients to the self-hosting instructions is the
// wrong door, and that footer reads the link straight out of Blade.
test('the mail footers resolve the link rather than reading the config', function () {
    foreach (['html', 'text'] as $format) {
        $footer = file_get_contents(resource_path("views/vendor/mail/{$format}/footer.blade.php"));

        expect($footer)->toContain('OfficialLinks')
            ->and($footer)->toContain("poweredBy('email')")
            ->and($footer)->not->toContain("config('projectsend.links.website')");
    }
});

// The link carries noreferrer, so the tag is the only way the project can
// tell these visits from somebody typing the address. It has to say that
// much and nothing more: a tag that varied per installation would tell the
// project which installation a visitor came from, which is exactly what
// noreferrer is there to withhold.
test('the powered-by link is the front door with a fixed origin tag', function (Edition $edition, string $website) {
    $links = officialLinks($edition);

    expect($links['website'])->toBe($website)
        ->and($links['powered_by'])->toBe($website.'?utm_source=projectsend-powered-by&utm_medium=referral&utm_campaign=public-page')
        ->and(app(OfficialLinks::class)->poweredBy('email'))->toBe($website.'?utm_source=projectsend-powered-by&utm_medium=referral&utm_campaign=email');
})->with([
    'self-hosted' => [Edition::Community, 'https://www.projectsend.org/'],
    'managed' => [Edition::Cloud, 'https://www.projectsend.cloud/'],
]);

test('the powered-by tag is the same on every installation', function () {
    $tagged = function (string $url, string $name): string {
        config()->set('app.url', $url);
        app(Settings::class)->set(Setting::SiteName, $name);

        return officialLinks(Edition::Community)['powered_by'];
    };

    $first = $tagged('https://files.first-agency.test', 'First Agency');
    $second = $tagged('https://share.second-firm.test', 'Second Firm');

    expect($first)->toBe($second)
        ->and($first)->not->toContain('first-agency')
        ->and($first)->not->toContain('First');
});

test('only the powered-by link is tagged', function () {
    $links = officialLinks(Edition::Community);

    expect($links['website'])->not->toContain('utm_')
        ->and($links['source'])->not->toContain('utm_')
        ->and(app(OfficialLinks::class)->website())->not->toContain('utm_');
});

test('a configured website that already has a query string keeps it', function () {
    config()->set('projectsend.links.website', 'https://example.test/?lang=en');

    expect(officialLinks(Edition::Community)['powered_by'])
        ->toBe('https://example.test/?lang=en&utm_source=projectsend-powered-by&utm_medium=referral&utm_campaign=public-page');
});

test('every page is handed the tagged link for the powered-by line', function () {
    officialLinks(Edition::Community);

    $this->actingAs($this->admin)->get('/system/about')->assertInertia(
        fn (AssertableInertia $page) => $page
            ->where('links.powered_by', 'https://www.projectsend.org/?utm_source=projectsend-powered-by&utm_medium=referral&utm_campaign=public-page')
            ->where('links.website', 'https://www.projectsend.org/'),
    );
});
