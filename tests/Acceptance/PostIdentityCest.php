<?php

namespace Tests\Acceptance;

use PHPUnit\Framework\Assert;
use Tests\Support\AcceptanceTester;

class PostIdentityCest
{
    public function renameHeading(AcceptanceTester $I): void
    {
        $I->amOnPage('/login');
        $I->fillField('password', $_ENV['LAMB_TEST_PASSWORD']);
        $I->click('Log in');
        $I->amOnPage('/');
        $I->fillField('contents', "# First title\n\nBody #identity");
        $I->click('Create post');
        $before = $this->entry($I, '/first-title');

        $I->amOnPage('/first-title');
        $id = $I->grabAttributeFrom('//button[contains(@class, "button-edit")]', 'data-id');
        $I->amOnPage('/edit/' . $id);
        $body = $I->grabValueFrom('textarea[name=contents]');
        Assert::assertStringContainsString('title:', $body);
        $I->fillField('contents', str_replace('First title', 'Second title', $body));
        $I->click('Update post');
        Assert::assertSame($before, $this->entry($I, '/second-title'));
        Assert::assertStringStartsWith('urn:uuid:', $before);
        $I->stopFollowingRedirects();
        $I->amOnPage('/first-title');
        $I->seeResponseCodeIs(301);
        $I->startFollowingRedirects();
        $I->amOnPage('/first-title');
        $I->seeCurrentUrlEquals('/second-title');
    }

    private function entry(AcceptanceTester $I, string $path): string
    {
        $I->amOnPage('/feed.json');
        $items = json_decode($I->grabPageSource(), true, flags: JSON_THROW_ON_ERROR)['items'];
        Assert::assertCount(1, $items);
        $id = $items[0]['id'];
        Assert::assertStringEndsWith($path, $items[0]['url']);
        foreach (['/feed', '/tag/identity/feed'] as $feed) {
            $I->amOnPage($feed);
            $xml = new \SimpleXMLElement($I->grabPageSource());
            Assert::assertSame($id, (string) $xml->entry->id);
            Assert::assertSame($items[0]['url'], (string) $xml->entry->link['href']);
        }
        $I->amOnPage('/tag/identity/feed.json');
        Assert::assertSame($id, json_decode($I->grabPageSource(), true, flags: JSON_THROW_ON_ERROR)['items'][0]['id']);

        return $id;
    }
}
