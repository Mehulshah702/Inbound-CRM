<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    protected $guarded = [];
    protected $casts = ['is_active' => 'boolean', 'price' => 'float', 'mrp' => 'float', 'prices' => 'array', 'gst_rate' => 'float'];

    /** Customer types with their own price list. Farmers (and anyone without a type) pay the normal price. */
    public const TYPES = ['farmer' => 'Farmer', 'retailer' => 'Retailer', 'dealer' => 'Dealer', 'distributor' => 'Distributor'];

    public function priceFor(?string $type): float
    {
        $p = (array) ($this->prices ?? []);

        return (float) (($type && isset($p[$type]) && (float) $p[$type] > 0) ? $p[$type] : $this->price);
    }
}
