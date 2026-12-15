<?php

namespace App\Models;

use App\Enums\ShopType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['category_id', 'shop_id', 'name', 'selling_price', 'purchase_cost', 'has_staff_price', 'is_active'])]
#[Hidden(['purchase_cost'])]
class Product extends Model
{
    use HasFactory;

    /** @var array<string, mixed> Mirrors the DB default so new models are active before reload. */
    protected $attributes = ['is_active' => true, 'has_staff_price' => false];

    protected function casts(): array
    {
        return [
            'selling_price' => 'decimal:2',
            'purchase_cost' => 'decimal:2',
            'has_staff_price' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * Branch that created this product through a local stock-in; null for the Main Shop catalogue.
     *
     * @return BelongsTo<Shop, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(Shop::class, 'shop_id');
    }

    public function isLocal(): bool
    {
        return $this->shop_id !== null;
    }

    /**
     * The unit/staff price other branches may see for this product's stock at $shop, or null to
     * show "—". Never the purchase cost:
     *  - Tier 3 shops show no price at all;
     *  - a branch-local product shows its selling_price only once a real staff price was entered
     *    (has_staff_price), because before that its selling_price was a copy of its cost;
     *  - otherwise (Main catalogue product at the Main Shop or a Tier 2 shop) the selling_price.
     */
    public function staffPriceAt(Shop $shop): ?string
    {
        if ($shop->type === ShopType::Tier3) {
            return null;
        }
        if ($this->isLocal() && ! $this->has_staff_price) {
            return null;
        }

        return $this->selling_price;
    }

    /** @return HasMany<StockMovement, $this> */
    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    /** @return HasMany<ShopStock, $this> */
    public function stock(): HasMany
    {
        return $this->hasMany(ShopStock::class);
    }
}
