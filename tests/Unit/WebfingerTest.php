<?php

namespace Tests\Unit;

use Lamb\Config;
use PHPUnit\Framework\TestCase;

class WebfingerTest extends TestCase
{
    private const FORM = [
        'site_title' => 'Blog',
        'site_url' => 'https://blog.example',
        'author_name' => 'Alex',
        'fediverse_alias' => 'alex',
        'fediverse_account' => '@writer@social.example',
    ];
    private const ACTOR = 'https://actors.example/users/42';
    private const JRD = [
        'subject' => 'acct:writer@social.example',
        'links' => [['rel' => 'self', 'type' => 'application/activity+json', 'href' => self::ACTOR]],
    ];

    public function testDiscoveryAndReuse(): void
    {
        $this->assertSame([], Config\settings_form_errors(self::FORM));
        $actor = Config\discover_actor(self::FORM, '', function ($url) {
            $this->assertSame('https://social.example/.well-known/webfinger?resource=acct%3Awriter%40social.example', $url);
            return ['status' => 200, 'body' => json_encode(self::JRD)];
        });
        $this->assertSame(self::ACTOR, $actor);
        $ini = Config\form_to_ini(self::FORM, '', actor: $actor);
        $this->assertSame(self::ACTOR, Config\discover_actor(self::FORM, $ini, fn() => $this->fail()));
        $this->assertSame('alex', Config\parse_ini_safe($ini)['fediverse_alias']);
        $this->assertArrayNotHasKey('fediverse_actor', Config\parse_ini_safe(Config\form_to_ini([], $ini)));
    }

    public function testEquivalentHandlesReuseTheActorDuringAnOutage(): void
    {
        $ini = Config\form_to_ini(self::FORM, '', actor: self::ACTOR);
        foreach (['writer@social.example', '@Writer@Social.Example'] as $account) {
            $form = ['fediverse_account' => $account] + self::FORM;
            $this->assertSame(self::ACTOR, Config\discover_actor($form, $ini, fn() => $this->fail('Unexpected lookup')));
        }

        $changed = ['fediverse_account' => '@other@social.example'] + self::FORM;
        $this->assertNull(Config\discover_actor($changed, $ini, fn() => null));
    }

    public function testDiscoveryKeepsHttpsAndAcceptsCanonicalCase(): void
    {
        $fetch = function ($url, $opts) {
            $this->assertTrue($opts['https_only'] ?? false);
            return ['status' => 200, 'body' => json_encode(self::JRD)];
        };
        $form = ['fediverse_account' => '@Writer@Social.Example'] + self::FORM;
        $this->assertSame(self::ACTOR, Config\discover_actor($form, '', $fetch));
        $this->assertTrue(Config\is_core_setting('fediverse_actor'));
    }

    public function testRejectsAnInsecureRedirect(): void
    {
        $fetch = fn($url) => str_starts_with($url, 'https:')
            ? ['status' => 302, 'headers' => ['Location: http://social.example/']]
            : ['status' => 200, 'body' => 'insecure'];
        $this->assertNull(\Lamb\Http\fetch_guarded('https://social.example/', ['https_only' => true], 5, fn() => ['8.8.8.8'], $fetch));
    }

    public function testRefusesInvalidPairsAndResponses(): void
    {
        foreach (['', '@alex@blog.example', 'writer@bad/path', 'a@@example.org'] as $account) {
            $this->assertNotEmpty(Config\settings_form_errors(['fediverse_account' => $account] + self::FORM));
        }
        $this->assertNotEmpty(Config\settings_form_errors(['fediverse_alias' => 'bad name'] + self::FORM));
        foreach ([null, [], ['subject' => 'acct:other@example.org'] + self::JRD, ['links' => []] + self::JRD] as $doc) {
            $fetch = fn() => $doc === null ? null : ['status' => 200, 'body' => json_encode($doc)];
            $this->assertNull(Config\discover_actor(self::FORM, '', $fetch));
        }
    }
}
