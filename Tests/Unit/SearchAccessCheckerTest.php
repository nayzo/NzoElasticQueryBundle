<?php

declare(strict_types=1);

namespace Nzo\ElasticQueryBundle\Tests\Unit;

use Nzo\ElasticQueryBundle\Security\SearchAccessChecker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\OptionsResolver\Exception\InvalidOptionsException;
use Symfony\Component\OptionsResolver\Exception\MissingOptionsException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

class SearchAccessCheckerTest extends TestCase
{
    public function testAnEmptyRoleFailsBeforeCallingTheAuthorizationChecker(): void
    {
        $authorization = $this->createMock(AuthorizationCheckerInterface::class);
        $authorization->expects(self::never())->method('isGranted');
        $this->expectException(InvalidOptionsException::class);

        (new SearchAccessChecker($authorization))->handleSearchAccess(['role' => ' ']);
    }

    public function testAnAccessMessageAloneDoesNotSilentlyMakeTheSearchPublic(): void
    {
        $this->expectException(MissingOptionsException::class);

        (new SearchAccessChecker())->handleSearchAccess(['message' => 'Search requires a role.']);
    }
}
