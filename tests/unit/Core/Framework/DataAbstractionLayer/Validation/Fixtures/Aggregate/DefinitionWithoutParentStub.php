<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Validation\Fixtures\Aggregate;

use Shopware\Core\Framework\Log\Package;
use Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Validation\Fixtures\DefinitionStub;

/**
 * @internal
 *
 * An aggregate definition without a parent definition, used to test the notice output of the validator.
 */
#[Package('framework')]
class DefinitionWithoutParentStub extends DefinitionStub
{
}
