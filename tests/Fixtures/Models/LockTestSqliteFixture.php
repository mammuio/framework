<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

use Mammu\Model\Attributes\Column;
use Mammu\Model\Attributes\Database;
use Mammu\Model\Attributes\Generated;
use Mammu\Model\Attributes\PrimaryKey;
use Mammu\Model\Attributes\Table;
use Mammu\Model\Model;
use Mammu\Model\ModelTrait;

#[Table('lock_test')]
#[Database('default')]
class LockTestSqliteFixture extends Model {
    use ModelTrait;

    #[PrimaryKey]
    #[Generated]
    #[Column('id')]
    public ?int $id = null;

    #[Column('name')]
    public ?string $name = null;
}
