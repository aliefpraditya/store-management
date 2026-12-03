<?php

namespace App\Models;

use Database\Factories\CategoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * Lives in the store database. Categories are flat in Phase 1.
 *
 * Every store has the mixed paint category: the home of what a tinted paint is made of (the bases and the colorants),
 * which is not sold on its own. A tinted paint is sold under its base, so its sales are the sales of this category.
 */
#[Fillable(['name'])]
class Category extends Model implements AuditableContract
{
    public const MIXED_PAINT_NAME = 'Cat Campur';

    /** @use HasFactory<CategoryFactory> */
    use Auditable, HasFactory;

    /**
     * Whether a typed or stored category name is the mixed paint category, whatever its letter case or spacing: what is kept in
     * it is not sold on its own, so the item form takes no selling unit for it and saving puts every unit out of sale.
     */
    public static function isMixedPaintName(string $name): bool
    {
        return mb_strtolower(trim($name)) === mb_strtolower(self::MIXED_PAINT_NAME);
    }

    public function isMixedPaint(): bool
    {
        return self::isMixedPaintName($this->name);
    }
}
