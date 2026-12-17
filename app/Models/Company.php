<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class Company extends Model
{
    protected $fillable = [
        'user_id',
        'name',
        'description',
        'social_logo_path',
        'active',
    ];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function publicationProfiles(): HasMany
    {
        return $this->hasMany(WordPressSite::class);
    }

    public function sourceSites(): HasMany
    {
        return $this->hasMany(SourceSite::class);
    }

    public function aiArticles(): HasMany
    {
        return $this->hasMany(AiArticle::class);
    }

    public function socialLogoUrl(): ?string
    {
        if (filled($this->social_logo_path) && Storage::disk('public')->exists($this->social_logo_path)) {
            return Storage::disk('public')->url($this->social_logo_path);
        }

        return $this->isPulsosur() ? asset('assets/img/pulsosur-logo.png') : null;
    }

    public function socialLogoAbsolutePath(): ?string
    {
        if (filled($this->social_logo_path) && Storage::disk('public')->exists($this->social_logo_path)) {
            return Storage::disk('public')->path($this->social_logo_path);
        }

        $pulsosurLogo = public_path('assets/img/pulsosur-logo.png');

        return $this->isPulsosur() && is_file($pulsosurLogo) ? $pulsosurLogo : null;
    }

    private function isPulsosur(): bool
    {
        return str_contains(Str::lower((string) $this->name), 'pulsosur');
    }
}
