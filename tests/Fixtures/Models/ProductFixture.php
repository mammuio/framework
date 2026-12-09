<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

use Mammu\Model\Attributes\Column;
use Mammu\Model\Attributes\Generated;
use Mammu\Model\Attributes\PrimaryKey;
use Mammu\Model\Attributes\Table;
use Mammu\Model\Model;
use Mammu\Model\ModelTrait;

#[Table('products')]
class ProductFixture extends Model {
    use ModelTrait;

    #[PrimaryKey]
    #[Generated]
    #[Column('id')]
    public ?int $id = null;

    #[Column('user_id')]
    public ?int $userId = null;

    #[Column('title')]
    public ?string $title = null;

    #[Column('price')]
    public float|int|null $price = null;
}
