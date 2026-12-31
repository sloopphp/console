<?php

declare(strict_types=1);

namespace App\Models;

use BcMath\Number;
use DateTimeImmutable;

final readonly class Item
{
    public int $orderId;

    public ?string $address1;

    public function __construct(
        public int $id,
        int $order_id,
        public float $weight,
        public bool $sold,
        ?string $address_1,
        public ?DateTimeImmutable $shipped,
        public Number $price,
    ) {
        $this->orderId  = $order_id;
        $this->address1 = $address_1;
    }
}
