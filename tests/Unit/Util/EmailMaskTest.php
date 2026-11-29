<?php

declare(strict_types=1);

namespace App\Tests\Unit\Util;

use App\Util\EmailMask;
use PHPUnit\Framework\TestCase;

final class EmailMaskTest extends TestCase
{
    public function testMasksTheLocalPartButKeepsTheDomain(): void
    {
        self::assertSame('m***@exemple.ca', EmailMask::mask('marie@exemple.ca'));
        self::assertSame('a***@b.ca', EmailMask::mask('a@b.ca'));
        self::assertSame('***', EmailMask::mask('pas-un-courriel'));
    }
}
