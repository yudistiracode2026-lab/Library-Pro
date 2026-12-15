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
