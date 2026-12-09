<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

use Mammu\Model\Attributes\Column;
use Mammu\Model\Attributes\ColumnCreatedDate;
use Mammu\Model\Attributes\ColumnUpdatedDate;
use Mammu\Model\Attributes\Database;
use Mammu\Model\Attributes\Generated;
use Mammu\Model\Attributes\Nullable;
use Mammu\Model\Attributes\PrimaryKey;
use Mammu\Model\Attributes\Standard;
use Mammu\Model\Attributes\Table;
use Mammu\Model\Attributes\Type;
use Mammu\Model\Model;
use Mammu\Model\ModelTrait;

#[Table('users')]
#[Database('default')]
class UserFixture extends Model {
    use ModelTrait;

    #[PrimaryKey]
    #[Generated]
    #[Column('id')]
    #[Type('INT UNSIGNED AUTO_INCREMENT')]
    public ?int $id = null;

    #[Column('name')]
    #[Type('VARCHAR(255) NOT NULL')]
    #[Nullable(false)]
    public ?string $name = null;

    #[Column('email')]
    #[Type('VARCHAR(255) NOT NULL')]
    #[Nullable(false)]
    public ?string $email = null;

    #[Column('role')]
    #[Standard('member')]
    public ?string $role = null;

    #[Column('token')]
    #[Standard('UUIDV7')]
    public ?string $token = null;

    #[Column('created_at')]
    #[Type('timestamp')]
    #[ColumnCreatedDate]
    public mixed $createdAt = null;

    #[Column('updated_at')]
    #[Type('timestamp')]
    #[ColumnUpdatedDate]
    public mixed $updatedAt = null;
}
