<?php

declare(strict_types=1);

use App\Models\User;
use Database\Seeders\RoleSeeder;

it('keeps every setting in the one form, each on a tab that has a link', function () {
    $this->seed(RoleSeeder::class);

    $html = $this->actingAs(User::factory()->admin()->create())
        ->get(route('admin.settings.index'))->assertOk()->getContent();

    $page = new DOMDocument;
    @$page->loadHTML($html);
    $find = new DOMXPath($page);
    $ids = fn (string $query): array => array_map(
        fn (DOMNode $node): string => ltrim((string) $node->nodeValue, '#'),
        iterator_to_array($find->query($query)),
    );

    expect($ids('//a[@data-settings-link]/@href'))->toBe($ids('//section[@data-settings-tab]/@id'))->not->toBeEmpty();

    // Addresses other screens link to, and the fields a save must carry.
    foreach (['answers', 'levels', 'leaderboards', 'certificates', 'phone-verification', 'complete-profiles', 'whatsapp-assistant', 'screenshots-in-the-app', 'storage'] as $id) {
        expect($find->query("//form//section[@data-settings-tab]//*[@id='{$id}']")->length)->toBe(1, $id);
    }

    foreach (['show_answer_explanations', 'level_endless_step', 'certificate_rank_limit', 'require_complete_profile', 'whatsapp_assistant', 'phone_verification_method', 'storage_disk', 'image_quality'] as $name) {
        expect($find->query("//form//section[@data-settings-tab]//*[@name='{$name}']")->length)->toBeGreaterThan(0, $name);
    }
});
