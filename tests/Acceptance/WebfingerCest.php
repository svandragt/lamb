<?php

namespace Tests\Acceptance;

use Tests\Support\AcceptanceTester;

class WebfingerCest
{
    /** @group seeds-db */
    public function onlyTheConfiguredAddressResolves(AcceptanceTester $I): void
    {
        $path = '/.well-known/webfinger';
        $query = '?resource=acct%3Aalex%40blog.example';
        $I->amOnPage($path . $query);
        $I->seeResponseCodeIs(404);
        $I->haveStoredSettings("site_url = https://blog.example\nfediverse_alias = alex\n"
            . "fediverse_account = @writer@social.example\nfediverse_actor = https://actors.example/users/42\n");
        $I->amOnPage($path . $query);
        $I->seeResponseCodeIs(200);
        $I->seeInSource('acct:writer@social.example');
        $I->seeInSource('https://actors.example/users/42');
        $I->amOnPage($path . '?resource=acct:Alex@Blog.Example');
        $I->seeResponseCodeIs(200);
        foreach (['', '?resource[]=bad', '?resource=acct:other@blog.example', '?resource=acct:alex@other.example', '/extra' . $query] as $suffix) {
            $I->amOnPage($path . $suffix);
            $I->seeResponseCodeIs(404);
        }
    }
}
