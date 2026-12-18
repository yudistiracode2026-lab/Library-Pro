<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BookCopy extends Model
{
    public const AVAILABLE = 'tersedia';

    public const LOANED = 'dipinjam';

    /** Returned damaged (or found damaged in stock-taking), waiting for repair. */
    public const REPAIR = 'perbaikan';

    /** Not found during stock-taking. */
    public const LOST = 'hilang';

    /** acquisition and donor: each copy's own, as copies of one title can be bought or donated. */
    protected $fillable = ['book_id', 'code', 'status', 'acquisition', 'donor'];

    /** The inventory number in the copy's code ("26SM22610" -> 22610), if it has one. */
    public function inventoryNumber(): ?int
    {
        return preg_match(Book::COPY_CODE, $this->code, $m) ? (int) $m[3] : null;
    }

    /** The year of acquisition in the copy's code ("98p199986" -> 1998, "26SM22610" -> 2026). */
    public function acquiredYear(): ?int
    {
        if (! preg_match(Book::COPY_CODE, $this->code, $m)) {
            return null;
        }
        $year = intdiv(now()->year, 100) * 100 + (int) $m[1];

        return $year > now()->year ? $year - 100 : $year;
    }

    /**
     * @return BelongsTo<Book, $this>
     */
    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }

    /**
     * @return HasMany<Loan, $this>
     */
    public function loans(): HasMany
    {
        return $this->hasMany(Loan::class);
    }
}
