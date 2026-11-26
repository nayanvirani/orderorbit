<?php

namespace App\Models\Documents;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A certificate made for each order, or the same PDF for everyone, sent with automation emails (G42). */
class ProductDocument extends Model
{
    public const MAX_FILE = 10 * 1024 * 1024;

    protected $fillable = ['store_id', 'name', 'kind', 'file_name', 'file_size', 'file_data', 'file_path', 'file_mime', 'match', 'match_items', 'match_tag', 'per', 'link_days',
        'certificate', 'logo', 'active', 'show_on_order_page'];

    /** Files a document can be (Order downloads and product documents). */
    public const MIMES = [
        'pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'gif' => 'image/gif',
        'zip' => 'application/zip', 'epub' => 'application/epub+zip', 'mp3' => 'audio/mpeg', 'mp4' => 'video/mp4', 'txt' => 'text/plain', 'csv' => 'text/csv',
    ];

    /** Largest upload in MB (the bucket); without a bucket, files stay in the database up to 10 MB. */
    public const MAX_MB = 100;

    /** How long download links work, in days (0 = as long as the order exists). */
    public const LINK_DAYS = [7 => '7 days', 30 => '30 days', 365 => '1 year', 0 => 'As long as the order exists'];

    // The file itself is never sent to the admin pages.
    protected $hidden = ['file_data', 'logo'];

    protected function casts(): array
    {
        return ['match_items' => 'array', 'certificate' => 'array', 'active' => 'boolean', 'show_on_order_page' => 'boolean', 'link_days' => 'integer'];
    }

    public function issued(): HasMany
    {
        return $this->hasMany(IssuedDocument::class);
    }

    /** The certificate's wording and options, with defaults. */
    public function certificateSettings(): array
    {
        return array_merge([
            'heading' => 'Certificate of Authenticity', 'intro' => 'This certifies that', 'owns' => 'owns',
            'show_name' => true, 'serial_prefix' => '', 'signature' => '', 'footer' => '', 'show_qr' => true, 'accent' => '#1f2328',
        ], (array) $this->certificate);
    }
}
