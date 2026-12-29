<?php

namespace App\Models;

use App\Services\Desktop\CredentialStore;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

class Account extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $hidden = ['imap_password', 'smtp_password', 'desktop_token'];

    protected function casts(): array
    {
        return [
            'exclude_from_unread' => 'boolean',
            'imap_cache_message_limit' => 'integer',
            'imap_cache_full' => 'boolean',
            'imap_cache_sync_interval' => 'integer',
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

    public function getImapPasswordAttribute(): ?string
    {
        return app(CredentialStore::class)->get($this, 'imap');
    }

    public function setImapPasswordAttribute($value): void
    {
        $this->attributes['imap_password'] = ($value === null || $value === '')
            ? null
            : Crypt::encryptString((string) $value);
    }

    public function getSmtpPasswordAttribute(): ?string
    {
        return app(CredentialStore::class)->get($this, 'smtp');
    }

    public function setSmtpPasswordAttribute($value): void
    {
        $this->attributes['smtp_password'] = ($value === null || $value === '')
            ? null
            : Crypt::encryptString((string) $value);
    }

    public function seenMessages(): HasMany
    {
        return $this->hasMany(SeenMessage::class);
    }

    /**
     * Accounts that count towards the summary unread total.
     */
    public function scopeCountedUnread($query)
    {
        return $query->where('exclude_from_unread', false);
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

    public static function isImapAuthError(string $error): bool
    {
        $error = trim($error);

        if ($error === '') {
            return false;
        }

        return (bool) preg_match('/authenticat\w*.*(?:fail|required|invalid)|(?:fail\w*|invalid|required).*authenticat\w*|login failed|invalid credentials|NEOBHODIM parol/i', $error);
    }

    public function imapAuthFailed(): bool
    {
        return self::isImapAuthError((string) $this->last_poll_error);
    }
}
