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

        $logo = $this->bundledSocialLogo();

        return $logo ? asset($logo) : null;
    }

    public function socialLogoAbsolutePath(): ?string
    {
        if (filled($this->social_logo_path) && Storage::disk('public')->exists($this->social_logo_path)) {
            return Storage::disk('public')->path($this->social_logo_path);
        }

        $logo = $this->bundledSocialLogo();

        return $logo ? public_path($logo) : null;
    }

    private function bundledSocialLogo(): ?string
    {
        // Exact aliases only. "pulsorsur" is the original company name in production.
        $filename = match (Str::slug((string) $this->name)) {
            'pulsorsur', 'pulsosur', 'pulso-sur', 'pulso-sur-noticias' => 'pulso-sur.png',
            'noticias-puerto-morelos' => 'puerto-morelos.png',
            'web-tulum-noticias', 'webtulum-noticias' => 'web-tulum.png',
            'cancun-news', 'cancunews' => 'cancunews.png',
            '5avnews', '5av-news' => '5avnews.png',
            'yucatan-noticias' => 'yucatan-noticias.jpg',
            'noticias-campeche' => 'noticias-campeche.jpg',
            'tramafax-politico' => 'tramafax-politico.jpg',
            default => null,
        };

        return $filename ? 'assets/img/brands/'.$filename : null;
    }
}
