<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Account extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'imap_password' => 'encrypted',
            'smtp_password' => 'encrypted',
            'imap_verify_tls' => 'boolean',
            'smtp_verify_tls' => 'boolean',
            'is_active' => 'boolean',
            'smtp_max_message_size' => 'integer',
            'last_polled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Account $account) {
            if (empty($account->desktop_token)) {
                $account->desktop_token = Str::random(48);
            }
        });
    }

    public function seenMessages(): HasMany
    {
        return $this->hasMany(SeenMessage::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function imapScheme(): ?string
    {
        return match ($this->imap_encryption) {
            'ssl' => 'ssl',
            'starttls' => 'tls',
            default => null,
        };
    }

    public function smtpScheme(): ?string
    {
        return match ($this->smtp_encryption) {
            'ssl' => 'ssl',
            'starttls' => 'tls',
            default => null,
        };
    }

    public function imapHostUri(): string
    {
        $scheme = $this->imapScheme();

        return ($scheme ? $scheme . '://' : '') . $this->imap_host . ':' . $this->imap_port;
    }

    public function smtpHostUri(): string
    {
        $scheme = $this->smtpScheme();

        return ($scheme ? $scheme . '://' : '') . $this->smtp_host . ':' . $this->smtp_port;
    }
}
