<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

use Mammu\Model\Attributes\Column;
use Mammu\Model\Attributes\ColumnDeletedDate;
use Mammu\Model\Attributes\Generated;
use Mammu\Model\Attributes\PrimaryKey;
use Mammu\Model\Attributes\Table;
use Mammu\Model\Attributes\Type;
use Mammu\Model\Model;
use Mammu\Model\ModelTrait;

#[Table('notes')]
class SoftDeleteNoteFixture extends Model {
    use ModelTrait;

    #[PrimaryKey]
    #[Generated]
    #[Column('id')]
    public ?int $id = null;

    #[Column('title')]
    public ?string $title = null;

    #[Column('deleted_at')]
    #[ColumnDeletedDate]
    #[Type('timestamp')]
    public mixed $deletedAt = null;
}
