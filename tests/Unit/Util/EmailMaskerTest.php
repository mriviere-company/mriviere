<?php

declare(strict_types=1);

namespace App\Tests\Unit\Util;

use App\Util\EmailMasker;
use PHPUnit\Framework\TestCase;

final class EmailMaskerTest extends TestCase
{
    public function testMasksLocalPart(): void
    {
        $this->assertSame('j•••@gmail.com', EmailMasker::mask('jean.dupont@gmail.com'));
    }

    public function testHandlesMissingAt(): void
    {
        $this->assertSame('•••', EmailMasker::mask('not-an-email'));
        $this->assertSame('•••', EmailMasker::mask(''));
    }
}
