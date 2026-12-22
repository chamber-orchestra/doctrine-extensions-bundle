<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\DoctrineExtensionsBundle\Filter;

use ChamberOrchestra\DoctrineExtensionsBundle\Contracts\Entity\SoftDeleteInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query\Filter\SQLFilter;

class SoftDeleteFilter extends SQLFilter
{
    private const string DELETED_DATETIME = 'deletedDatetime';

    /** @var array<class-string, bool> */
    private array $disabled = [];

    /** @var array<class-string, bool> */
    private array $softDeleteCache = [];

    public function addFilterConstraint(ClassMetadata $targetEntity, string $targetTableAlias): string
    {
        $class = $targetEntity->getName();

        if (($this->disabled[$class] ?? false) === true) {
            return '';
        }

        if (($this->disabled[$targetEntity->rootEntityName] ?? false) === true) {
            return '';
        }

        if (!($this->softDeleteCache[$class] ??= \is_a($class, SoftDeleteInterface::class, true))) {
            return '';
        }

        $column = $targetEntity->getColumnName(self::DELETED_DATETIME);

        return $targetTableAlias.'.'.$column.' IS NULL';
    }

    /** @param class-string $class */
    public function disableForEntity(string $class): void
    {
        if (isset($this->disabled[$class])) {
            return;
        }

        $this->disabled[$class] = true;
        $this->syncState();
    }

    /** @param class-string $class */
    public function enableForEntity(string $class): void
    {
        if (!isset($this->disabled[$class])) {
            return;
        }

        unset($this->disabled[$class]);
        $this->syncState();
    }

    /** The disabled set must be part of the filter state (SQLFilter::__toString), or the DQL/SQL caches are shared between states. */
    private function syncState(): void
    {
        $classes = \array_keys($this->disabled);
        \sort($classes);
        $this->setParameterList('disabled', $classes);
    }

    public function clearCache(): void
    {
        $this->softDeleteCache = [];
    }
}
