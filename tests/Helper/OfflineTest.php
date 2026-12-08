<?php
namespace Tests\Helper;

use OSC\Exceptions\OfflineException;
use OSC\Helper\Offline;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Offline::class)]
#[CoversClass(OfflineException::class)]
class OfflineTest extends TestCase
{
    protected function tearDown(): void
    {
        Offline::setEnabled(false);
    }

    public function testOnlineUntilSwitchedOn(): void
    {
        $this->assertFalse(Offline::isEnabled());
        Offline::setEnabled(true);
        $this->assertTrue(Offline::isEnabled());
    }

    public function testAssertOnlinePassesWhenOnline(): void
    {
        Offline::assertOnline('query the Omeka.org repository');

        $this->addToAssertionCount(1);
    }

    public function testAssertOnlineThrowsWhenOffline(): void
    {
        Offline::setEnabled(true);

        $this->expectException(OfflineException::class);
        $this->expectExceptionMessage(
            'Offline mode: cannot query the Omeka.org repository. Drop --offline or unset OMEKA_S_CLI_OFFLINE.'
        );

        Offline::assertOnline('query the Omeka.org repository');
    }

    public function testAssertOnlineSuggestsTheAlternative(): void
    {
        Offline::setEnabled(true);

        $this->expectExceptionMessage(
            "Offline mode: cannot look up 'Common' in the module repositories. Pass a release ZIP URL/path or git "
            . 'source instead, or drop --offline / unset OMEKA_S_CLI_OFFLINE.'
        );

        Offline::assertOnline("look up 'Common' in the module repositories", 'pass a release ZIP URL/path or git source instead');
    }
}
