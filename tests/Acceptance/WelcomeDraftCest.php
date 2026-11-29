<?php

namespace Tests\Acceptance;

use Tests\Support\AcceptanceTester;

/**
 * A new install starts with a welcome draft that links to the maintainer's
 * "Do you run Lamb?" post (#1004). The suite deletes the database before every
 * test, so each test here begins on a fresh install.
 */
class WelcomeDraftCest
{
    private const TITLE = 'Hello from Lamb';

    private function login(AcceptanceTester $I): void
    {
        $I->amOnPage('/login');
        $I->fillField('password', $_ENV['LAMB_TEST_PASSWORD']);
        $I->click('Log in');
    }

    public function testTheOwnerSeesTheWelcomeDraftOnAFreshInstall(AcceptanceTester $I): void
    {
        $this->login($I);

        $I->amOnPage('/drafts');

        $I->see(self::TITLE);
        $I->seeLink('Lamb', DO_YOU_RUN_LAMB_URL);
    }

    public function testAnAnonymousRequestLeavesTheDraftPendingUntilTheOwnerLogsIn(AcceptanceTester $I): void
    {
        $I->amOnPage('/');
        $I->seeWelcomeDraftPending();
        $I->seePostCountIs(0);

        $this->login($I);
        $I->amOnPage('/drafts');

        $I->see(self::TITLE);
        $I->dontSeeWelcomeDraftPending();
        $I->seePostCountIs(1);
    }

    public function testAVisitorCannotSeeTheWelcomeDraft(AcceptanceTester $I): void
    {
        $this->login($I);
        $I->amOnPage('/logout');

        $I->amOnPage('/');
        $I->dontSee(self::TITLE);

        $I->amOnPage('/hello-from-lamb');
        $I->seeResponseCodeIs(404);
    }

    public function testDeletingTheDraftKeepsItGone(AcceptanceTester $I): void
    {
        $this->deleteTheDraft($I);

        // Each request boots the database again; none of them may bring the draft back.
        $I->amOnPage('/drafts');
        $I->dontSee(self::TITLE);
        $I->amOnPage('/');
        $I->amOnPage('/drafts');
        $I->dontSee(self::TITLE);

        $I->amOnPage('/trash');
        $I->see(self::TITLE);
    }

    /**
     * @group module-webmention
     */
    public function testDeletingTheDraftSendsNothing(AcceptanceTester $I): void
    {
        $this->deleteTheDraft($I);

        $I->seeNoWebmentionQueued();
    }

    public function testPublishingTheDraftTakesItOffTheDrafts(AcceptanceTester $I): void
    {
        $this->publishTheDraft($I);

        $I->amOnPage('/drafts');
        $I->dontSee(self::TITLE);
    }

    /**
     * @group module-webmention
     */
    public function testPublishingTheDraftQueuesAWebmentionToTheTargetPost(AcceptanceTester $I): void
    {
        $this->publishTheDraft($I);

        $I->seeWebmentionQueueIs([DO_YOU_RUN_LAMB_URL]);
    }

    private function deleteTheDraft(AcceptanceTester $I): void
    {
        $this->login($I);
        $I->amOnPage('/drafts');
        $I->submitForm('//article[contains(., "' . self::TITLE . '")]//form[contains(@class,"form-delete")]', []);
    }

    private function publishTheDraft(AcceptanceTester $I): void
    {
        $this->login($I);
        $I->amOnPage('/drafts');
        $id = (string) $I->grabAttributeFrom(
            '//article[contains(., "' . self::TITLE . '")]//button[contains(@class, "button-edit")]',
            'data-id'
        );

        $I->amOnPage('/edit/' . $id);
        $body = (string) $I->grabTextFrom('#contents');
        $I->fillField('contents', str_replace("draft: true\n", '', $body));
        $I->click('Update post');
    }
}
