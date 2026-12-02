<?php

namespace App\Models\OrderFiles;

use App\Models\Store;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An order with files, and who it belongs to (so only that customer can see them). */
class OrderFileOrder extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['email' => 'encrypted', 'lines' => 'array', 'notified_at' => 'datetime'];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function files(): HasMany
    {
        return $this->hasMany(OrderFile::class);
    }

    /** "#1042", "1042", " #1042 " → "1042". */
    public static function nameKey(string $name): string
    {
        return mb_strtoupper(preg_replace('/[\s#]+/u', '', $name));
    }

    public static function emailHash(?string $email): ?string
    {
        $email = mb_strtolower(trim((string) $email));

        return $email === '' ? null : hash_hmac('sha256', $email, (string) config('app.key'));
    }
}
