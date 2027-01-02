<?php

namespace Tests\Acceptance;

use Codeception\Example;
use PHPUnit\Framework\Assert;
use Tests\Support\AcceptanceTester;

/**
 * /settings is a form of labelled fields. Storage stays one INI text, so a save
 * has to keep every setting the form does not show.
 */
class SettingsFormCest
{
    private function login(AcceptanceTester $I): void
    {
        $I->amOnPage('/login');
        $I->fillField('password', $_ENV['LAMB_TEST_PASSWORD']);
        $I->click('Log in');
    }

    public function adminToolbarLinksTheFeedbackDiscussionOnEveryPage(AcceptanceTester $I): void
    {
        $this->login($I);
        foreach (['/', '/settings'] as $path) {
            $I->amOnPage($path);
            $I->seeElement('#admin-toolbar a[href="' . FEEDBACK_DISCUSSION_URL . '"][target="_blank"]');
            $I->see('Feedback', '#admin-toolbar a[href="' . FEEDBACK_DISCUSSION_URL . '"][target="_blank"]');
        }
    }

    public function requiredFieldsAreMarkedAndNoPlaceholderIdentityIsPrefilled(AcceptanceTester $I): void
    {
        $this->login($I);
        $I->amOnPage('/settings');

        foreach (['site_title', 'site_url', 'author_name'] as $field) {
            $I->seeElement("input[name=$field][required]");
        }
        // A fresh install has no author: the form must not offer the feed placeholder as one.
        $I->seeInField('author_name', '');
        $I->seeInField('author_email', '');
        $I->seeInField('site_title', 'My Microblog');
    }

    /** @group module-standardsite */
    public function standardSiteSettingsLinkToAccountSetup(AcceptanceTester $I): void
    {
        $this->login($I);
        $I->amOnPage('/settings');
        $I->seeElement('a[href="/standard-site/account"]');
        $I->click('Connect your AT Protocol account and check sync status');
        $I->seeElement('input[name="handle"]');
    }

    /** @group module-standardsite */
    public function standardSiteKeepsTheRootSlugAvailable(AcceptanceTester $I): void
    {
        $this->login($I);
        $I->amOnPage('/');
        $I->fillField('contents', "---\ntitle: Standard site\n---\nThis is an ordinary Lamb post.");
        $I->click('Create post');
        $I->amOnPage('/standard-site');
        $I->see('This is an ordinary Lamb post.');
    }

    public function exportTabOffersTheDownloadAsAButton(AcceptanceTester $I): void
    {
        $this->login($I);
        $I->amOnPage('/settings');

        $I->seeElement('#settings-panel-export a.button[href="/export"]');
        $I->see('Download export', '#settings-panel-export a.button');

        // The class is only a button if the active theme's stylesheet styles it.
        $href = $I->grabAttributeFrom('link[rel=stylesheet]', 'href');
        $I->amOnPage(strtok($href, '?'));
        $css = $I->grabPageSource();
        Assert::assertMatchesRegularExpression('/a\.button[^{]*\{[^}]*text-decoration: none/', $css);
    }

    /**
     * @group seeds-db
     */
    public function fediverseSettingsSurviveEditsUntilCleared(AcceptanceTester $I): void
    {
        $this->login($I);
        $I->haveStoredSettings("site_title = Blog\nsite_url = https://blog.example\nauthor_name = Alex\n"
            . "fediverse_alias = alex\nfediverse_account = @writer@social.example\nfediverse_actor = https://actors.example/users/42\n");
        $I->amOnPage('/settings');
        $I->seeInField('fediverse_alias', 'alex');
        $I->fillField('fediverse_account', '');
        $I->click('Save settings');
        $I->see('Enter a Fediverse alias');
        $I->seeInField('fediverse_alias', 'alex');
        $I->amOnPage('/settings');
        $I->seeInField('fediverse_account', '@writer@social.example');
        $I->fillField('fediverse_alias', 'newname');
        $I->click('Save settings');
        $I->amOnPage('/settings');
        $I->seeInField('fediverse_alias', 'newname');
        $I->seeInField('fediverse_account', '@writer@social.example');
        $I->seeStoredSettingsContain("fediverse_actor = https://actors.example/users/42\n");
        $I->fillField('fediverse_alias', '');
        $I->fillField('fediverse_account', '');
        $I->click('Save settings');
        $I->dontSeeStoredSettingsContain('fediverse_actor');
    }

    /**
     * @group module-network
     */
    public function savedValuesAreShownAgainOnReload(AcceptanceTester $I): void
    {
        $this->login($I);
        $I->amOnPage('/settings');
        $I->fillField('site_title', 'Notes from the shed');
        $I->fillField('site_url', 'https://example.com');
        $I->fillField('site_description', 'Engines and other hobbies');
        $I->selectOption('timezone', 'Europe/London');
        $I->fillField('author_name', 'Ada Lovelace');
        $I->fillField('author_email', 'ada@example.com');
        $I->fillField('menu_items', "Home = /\nAbout = about");
        $I->fillField('me', 'Mastodon = https://example.social/@ada');
        $I->uncheckOption('feeds_draft');
        $I->click('Save settings');
        $I->dontSee('Settings saved successfully.');

        $I->amOnPage('/settings');
        $I->seeInField('site_title', 'Notes from the shed');
        $I->seeInField('site_url', 'https://example.com');
        $I->seeInField('site_description', 'Engines and other hobbies');
        $I->seeOptionIsSelected('timezone', 'Europe/London');
        $I->seeInField('author_name', 'Ada Lovelace');
        $I->seeInField('author_email', 'ada@example.com');
        $I->seeInField('menu_items', "Home = /\nAbout = about");
        $I->seeInField('me', 'Mastodon = https://example.social/@ada');
        $I->dontSeeCheckboxIsChecked('feeds_draft');
    }

    /**
     * @group module-network
     * @group module-websub
     * @group module-micropub
     */
    public function theModulesSettingsShowInTheirFieldsetsAndSave(AcceptanceTester $I): void
    {
        $this->login($I);
        $I->amOnPage('/settings');
        $I->seeElement('fieldset:has(legend:contains("Feeds")) textarea[name=feeds]');
        $I->seeElement('fieldset:has(legend:contains("Feeds")) input[name=websub_hubs]');
        $I->seeElement('fieldset:has(legend:contains("IndieWeb")) input[name=token_endpoint][placeholder="https://tokens.indieauth.com/token"]');
        $I->fillField('site_title', 'Module settings');
        $I->fillField('site_url', 'https://example.com');
        $I->fillField('author_name', 'Ada Lovelace');
        $I->fillField('feeds', 'releases = https://example.com/releases.atom');
        $I->fillField('websub_hubs', 'https://hub.example/');
        $I->fillField('token_endpoint', 'https://tokens.example/token');
        $I->fillField('syndicate_to', 'https://bsky.app/profile/ada = Bluesky');
        $I->click('Save settings');

        $I->amOnPage('/settings');
        $I->seeInField('feeds', 'releases = https://example.com/releases.atom');
        $I->seeInField('websub_hubs', 'https://hub.example/');
        $I->seeInField('token_endpoint', 'https://tokens.example/token');
        $I->seeInField('syndicate_to', 'https://bsky.app/profile/ada = Bluesky');
        $I->seeCheckboxIsChecked('feeds_draft');
        $I->seeElement('link[rel="token_endpoint"][href="https://tokens.example/token"]');
    }

    public function anEmptyAuthorNameIsRefusedAndTheOtherTypedValuesStay(AcceptanceTester $I): void
    {
        $this->login($I);
        $I->amOnPage('/settings');
        $I->fillField('site_title', 'Typed but unsaved');
        $I->fillField('site_url', 'https://example.com');
        $I->fillField('author_name', '');
        $I->fillField('menu_items', 'Docs = /docs');
        $I->selectOption('timezone', 'Asia/Tokyo');
        $I->click('Save settings');

        $I->see('Author name is required.');
        $I->seeInField('site_title', 'Typed but unsaved');
        $I->seeInField('site_url', 'https://example.com');
        $I->seeInField('menu_items', 'Docs = /docs');
        $I->seeOptionIsSelected('timezone', 'Asia/Tokyo');

        // Nothing was stored.
        $I->amOnPage('/settings');
        $I->seeInField('site_title', 'My Microblog');
        $I->seeInField('site_url', '');
    }

    /**
     * @group seeds-db
     */
    public function resetToDefaultsStaysUsableWhileRequiredFieldsAreEmpty(AcceptanceTester $I): void
    {
        $this->login($I);
        $I->amOnPage('/settings');

        // A browser checks `required` fields before any submit button posts the
        // form. Reset is the way out of unreadable settings, where the fields are empty.
        $I->seeElement('button[value=reset][formnovalidate]');

        $I->haveStoredSettings("[unclosed\n=== not ini ===\n");
        $I->amOnPage('/settings');
        $I->click('Reset to defaults');
        $I->see('Settings reset to defaults.');
        $I->amOnPage('/settings');
        $I->seeInField('site_title', 'My Microblog');
    }

    /**
     * @group seeds-db
     */
    public function savingTheFormDropsRemovedSettingsOnceAndKeepsUnknownOnes(AcceptanceTester $I): void
    {
        $this->login($I);
        $I->haveStoredSettings(
            "site_title = Seeded\nsite_url = https://example.com\nauthor_name = Ada\ntheme = base\n"
            . "posts_per_page = 5\nmystery_key = kept\n\n[mystery_section]\nanswer = 42\n"
        );
        foreach (range(1, 6) as $number) {
            $I->amOnPage('/');
            $I->fillField('contents', "Post $number");
            $I->click('Create post');
        }

        $I->amOnPage('/settings');
        $I->fillField('site_description', 'Saved through the form');
        $I->click('Save settings');
        $I->dontSee('Settings saved successfully.');
        $I->see('`posts_per_page` was removed');
        $I->dontSee('mystery_section');

        $I->dontSeeStoredSettingsContain('posts_per_page');
        $I->seeStoredSettingsContain('mystery_key = kept');
        $I->seeStoredSettingsContain('answer = 42');
        $I->seeStoredSettingsContain('site_description = Saved through the form');

        // The second save has nothing left to report.
        $I->click('Save settings');
        $I->dontSee('was removed');

        // The removed page size no longer applies: all six posts fit on the one page of ten.
        $I->amOnPage('/');
        $I->seeNumberOfElements('article', 6);
        $I->dontSeeElement('nav.pagination a.next');
    }

    /**
     * @return array<string, array{theme: string}>
     */
    protected function themeProvider(): array
    {
        return [
            'base theme' => ['theme' => 'base'],
            '2026 theme' => ['theme' => '2026'],
        ];
    }

    /**
     * @dataProvider themeProvider
     * @group seeds-db
     * @group module-micropub
     */
    public function theIndieauthMetadataFieldPublishesItsLinkTagUntilCleared(AcceptanceTester $I, Example $example): void
    {
        $this->login($I);
        $I->haveStoredSettings(
            "site_title = Seeded\nsite_url = https://example.com\nauthor_name = Ada\ntheme = {$example['theme']}\n"
        );
        $metadata = 'https://indiekey.id/.well-known/oauth-authorization-server/s/abc123';

        $I->amOnPage('/');
        $I->dontSeeElement('link[rel="indieauth-metadata"]');

        $I->amOnPage('/settings');
        $I->fillField('indieauth_metadata', $metadata);
        $I->click('Save settings');
        $I->dontSee('Settings saved successfully.');
        $I->seeInField('indieauth_metadata', $metadata);

        $I->amOnPage('/');
        $I->seeElement("link[rel=\"indieauth-metadata\"][href=\"$metadata\"]");

        $I->amOnPage('/settings');
        $I->fillField('indieauth_metadata', '');
        $I->click('Save settings');

        $I->amOnPage('/');
        $I->dontSeeElement('link[rel="indieauth-metadata"]');

        // Later tests in the run expect the default theme.
        $I->haveStoredSettings("theme = base\n");
    }
}
