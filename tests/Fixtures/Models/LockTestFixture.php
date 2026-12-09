<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

use Mammu\Model\Attributes\Column;
use Mammu\Model\Attributes\Database;
use Mammu\Model\Attributes\Generated;
use Mammu\Model\Attributes\PrimaryKey;
use Mammu\Model\Attributes\Table;
use Mammu\Model\Attributes\Type;
use Mammu\Model\Model;
use Mammu\Model\ModelTrait;

#[Table('lock_test')]
#[Database('mysql')]
class LockTestFixture extends Model {
    use ModelTrait;

    #[PrimaryKey]
    #[Generated]
    #[Column('id')]
    #[Type('INT UNSIGNED AUTO_INCREMENT')]
    public ?int $id = null;

    #[Column('name')]
    public ?string $name = null;
}
