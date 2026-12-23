<?php

namespace App\Models;

use App\Support\DescriptionNormalizer;
use App\Traits\BelongsToHouse;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/** Regra automática da fila do banco: "descrição contém X → categoria Y / importar / ignorar". */
#[Fillable(['house_id', 'pattern', 'direction', 'category_id', 'action'])]
class BankRule extends Model
{
    use BelongsToHouse;

    public const ACTION_CATEGORIZE = 'categorize';
    public const ACTION_IMPORT = 'import';
    public const ACTION_IGNORE = 'ignore';

    public const ACTIONS = [self::ACTION_CATEGORIZE, self::ACTION_IMPORT, self::ACTION_IGNORE];

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function matches(?string $description, string $direction): bool
    {
        return ($this->direction === null || $this->direction === $direction)
            && DescriptionNormalizer::contains($description, $this->pattern);
    }

    /**
     * Regras da casa, das mais específicas (padrão mais longo) para as mais gerais:
     * "uber eats" ganha de "uber".
     *
     * @return Collection<int, self>
     */
    public static function forHouse(int $houseId): Collection
    {
        return self::query()
            ->where('house_id', $houseId)
            ->get()
            ->sortByDesc(fn (self $rule) => mb_strlen(DescriptionNormalizer::normalize($rule->pattern)))
            ->values();
    }

    /** @param Collection<int, self> $rules */
    public static function firstMatch(Collection $rules, ?string $description, string $direction): ?self
    {
        return $rules->first(fn (self $rule) => $rule->matches($description, $direction));
    }
}
