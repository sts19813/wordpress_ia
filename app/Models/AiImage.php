<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// Modelos de imágenes generadas por IA
class AiImage extends Model
{
    public const TYPE_MAIN = 'main';

    public const TYPE_VARIANT = 'variant';

    public const TYPE_THUMBNAIL = 'thumbnail';

    public const TYPE_BANNER = 'banner';

    public const TYPE_OG = 'og';

    /** Archivo de video original, conservado sin generación por IA. */
    public const TYPE_VIDEO = 'video';

    public const STATUS_PENDING = 'pending_generation';

    public const STATUS_GENERATED = 'generated';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'type',
        'ai_article_id',
        'title',
        'prompt',
        'seed',
        'model',
        'cost',
        'duration_ms',
        'resolution',
        'quality',
        'output_format',
        'output_compression',
        'tokens',
        'status',
        'source_context',
        'full_response',
        'image_url',
        'file_path',
        'mime_type',
        'generation_error',
    ];

    protected function casts(): array
    {
        return [
            'seed' => 'integer',
            'cost' => 'decimal:6',
            'duration_ms' => 'integer',
            'output_compression' => 'integer',
            'tokens' => 'array',
            'source_context' => 'array',
        ];
    }

    public static function typeOptions(): array
    {
        return [
            self::TYPE_MAIN => 'Imagen principal',
            self::TYPE_VARIANT => 'Variante',
            self::TYPE_THUMBNAIL => 'Miniatura',
            self::TYPE_BANNER => 'Banner',
            self::TYPE_OG => 'Imagen OG',
            self::TYPE_VIDEO => 'Video original',
        ];
    }

    public static function statusOptions(): array
    {
        return [
            self::STATUS_PENDING => 'Pendiente de generación',
            self::STATUS_GENERATED => 'Generada',
            self::STATUS_FAILED => 'Fallida',
        ];
    }

    public function typeLabel(): string
    {
        return self::typeOptions()[$this->type] ?? $this->type;
    }

    public function statusLabel(): string
    {
        return self::statusOptions()[$this->status] ?? $this->status;
    }

    public function isSocialTemplate(): bool
    {
        return $this->model === 'social-template' || data_get($this->source_context, 'origin') === 'social_template';
    }

    public function article(): BelongsTo
    {
        return $this->belongsTo(AiArticle::class, 'ai_article_id');
    }
}
