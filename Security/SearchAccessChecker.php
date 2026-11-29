<?php

/*
 * This file is part of the NzoElasticQueryBundle package.
 *
 * (c) Ala Eddine Khefifi <alakfpro@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Nzo\ElasticQueryBundle\Security;

use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/** @internal */
class SearchAccessChecker
{
    public function __construct(private readonly ?AuthorizationCheckerInterface $authorizationChecker = null)
    {
    }

    /** @param array<string, mixed> $accessOptions */
    public function handleSearchAccess(array $accessOptions = []): void
    {
        if ([] === $accessOptions) {
            return;
        }

        /** @var array{role: string, message: string} $options */
        $options = (new OptionsResolver())
            ->setRequired('role')
            ->setAllowedTypes('role', 'string')
            ->setAllowedValues('role', static fn (string $role): bool => '' !== trim($role))
            ->setDefault('message', 'Access Denied.')
            ->setAllowedTypes('message', 'string')
            ->resolve($accessOptions);

        if (true !== $this->authorizationChecker?->isGranted($options['role'])) {
            throw new AccessDeniedException($options['message']);
        }
    }
}
