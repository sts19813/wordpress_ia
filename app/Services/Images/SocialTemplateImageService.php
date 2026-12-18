<?php

namespace App\Services\Images;

use App\Models\AiArticle;
use App\Models\AiImage;
use App\Models\Company;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use UnexpectedValueException;

class SocialTemplateImageService
{
    private const WIDTH = 1080;

    private const HEIGHT = 1080;

    public function createForCompany(AiArticle $article, Company $company, string $text): ?AiImage
    {
        $source = $this->sourceImage($article);

        return $source ? $this->store($article, $company, $text, $source) : null;
    }

    public function createForSourceArticle(AiArticle $article, Company $company): AiImage
    {
        $headline = html_entity_decode(strip_tags($article->title), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // The draft already tried the source photo and the profile's AI fallback.
        try {
            return $this->store($article, $company, $headline, $this->sourceImage($article));
        } catch (UnexpectedValueException) {
            return $this->store($article, $company, $headline, null);
        }
    }

    private function store(AiArticle $article, Company $company, string $text, ?AiImage $source): AiImage
    {
        $logo = $company->socialLogoAbsolutePath();
        $hash = hash('sha256', implode('|', [
            'informativa-v2', $source?->id, $company->id, $text,
            $logo ? hash_file('sha256', $logo) : $company->name,
        ]));
        $existing = $article->images()
            ->where('model', 'social-template')
            ->get()
            ->first(fn (AiImage $image): bool => data_get($image->source_context, 'template.company_id') === $company->id
                && data_get($image->source_context, 'template.hash') === $hash
                && filled($image->file_path)
                && Storage::disk('local')->exists($image->file_path));

        if ($existing) {
            return $existing;
        }

        $binary = $this->render($source, $company, $text);
        $path = "ai-images/{$article->id}/social-template-{$company->id}-".substr($hash, 0, 16).'.jpg';
        if (! Storage::disk('local')->put($path, $binary)) {
            throw new RuntimeException('No se pudo guardar la plantilla social.');
        }

        return $article->images()->create([
            'type' => AiImage::TYPE_VARIANT,
            'title' => 'Plantilla social · '.$company->name,
            'prompt' => 'Plantilla informativa con titular y marca de la empresa.',
            'model' => 'social-template',
            'resolution' => self::WIDTH.'x'.self::HEIGHT,
            'quality' => 'high',
            'status' => AiImage::STATUS_GENERATED,
            'source_context' => [
                'origin' => 'social_template',
                'template' => [
                    'name' => 'informativa',
                    'company_id' => $company->id,
                    'source_image_id' => $source?->id,
                    'hash' => $hash,
                ],
            ],
            'file_path' => $path,
            'mime_type' => 'image/jpeg',
        ]);
    }

    private function sourceImage(AiArticle $article): ?AiImage
    {
        return $article->images
            ->filter(fn (AiImage $image): bool => $image->model !== 'social-template'
                && $image->status === AiImage::STATUS_GENERATED
                && $image->type !== AiImage::TYPE_VIDEO
                && ! str_starts_with((string) $image->mime_type, 'video/')
                && filled($image->file_path)
                && Storage::disk('local')->exists($image->file_path))
            ->sortBy(fn (AiImage $image): int => $image->type === AiImage::TYPE_MAIN ? 0 : 1)
            ->first();
    }

    private function render(?AiImage $source, Company $company, string $text): string
    {
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagejpeg')) {
            throw new RuntimeException('El servidor necesita la extensión GD para crear la plantilla social.');
        }

        $image = $source ? @imagecreatefromstring((string) Storage::disk('local')->get($source->file_path)) : null;

        if ($image === false) {
            throw new UnexpectedValueException('La imagen elegida no es válida para crear la plantilla social.');
        }

        try {
            $canvas = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
            if ($canvas === false) {
                throw new RuntimeException('No fue posible preparar la plantilla social.');
            }

            try {
                imagealphablending($canvas, true);
                if ($image) {
                    $this->copyCover($canvas, $image);
                    $this->decorate($canvas, $company, $text);
                } else {
                    $this->drawHeadlineCard($canvas, $company, $text);
                }

                ob_start();
                $encoded = imagejpeg($canvas, null, 92);
                $binary = ob_get_clean();

                if (! $encoded || ! is_string($binary) || $binary === '') {
                    throw new RuntimeException('No fue posible guardar la plantilla social.');
                }

                return $binary;
            } finally {
                $this->destroy($canvas);
            }
        } finally {
            if ($image) {
                $this->destroy($image);
            }
        }
    }

    private function drawHeadlineCard(\GdImage $canvas, Company $company, string $text): void
    {
        imagefill($canvas, 0, 0, 0x0D2047);
        imagefilledellipse($canvas, 1050, -420, 1680, 1430, 0x1C417F);
        imagefilledellipse($canvas, 130, 1490, 1650, 1090, 0x153368);
        imagefilledrectangle($canvas, 828, 896, 1000, 906, 0xFBB42A);
        $this->drawBrand($canvas, $company);
        $this->drawHeadline($canvas, $text, true);
    }

    private function copyCover(\GdImage $canvas, \GdImage $source): void
    {
        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);
        $scale = max(self::WIDTH / $sourceWidth, self::HEIGHT / $sourceHeight);
        $width = (int) ceil($sourceWidth * $scale);
        $height = (int) ceil($sourceHeight * $scale);
        $x = (int) floor((self::WIDTH - $width) / 2);
        $y = (int) floor((self::HEIGHT - $height) / 2);

        imagecopyresampled($canvas, $source, $x, $y, 0, 0, $width, $height, $sourceWidth, $sourceHeight);
    }

    /** Transparent overlay so previewing never requires uploading the original photo. */
    public function preview(Company $company, string $text): string
    {
        $canvas = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        imagesavealpha($canvas, true);
        imagealphablending($canvas, false);
        imagefill($canvas, 0, 0, imagecolorallocatealpha($canvas, 0, 0, 0, 127));
        imagealphablending($canvas, true);
        $this->decorate($canvas, $company, $text);

        ob_start();
        try {
            imagepng($canvas, null, 3);

            return ob_get_contents();
        } finally {
            ob_end_clean();
            $this->destroy($canvas);
        }
    }

    private function decorate(\GdImage $canvas, Company $company, string $text): void
    {
        imagefilledrectangle($canvas, 0, 754, 1079, 1079, imagecolorallocatealpha($canvas, 0, 0, 0, 72));
        $this->drawBrand($canvas, $company);
        $this->drawHeadline($canvas, $text);
    }

    private function drawBrand(\GdImage $canvas, Company $company): void
    {
        $path = $company->socialLogoAbsolutePath();
        $logo = $path ? @imagecreatefromstring((string) @file_get_contents($path)) : false;
        $light = $path && in_array(basename($path), ['puerto-morelos.png', 'cancunews.png', 'yucatan-noticias.jpg', 'noticias-campeche.jpg'], true);
        $color = $light ? 0xFFFFFF : 0x132C61;
        imagefilledellipse($canvas, 740, 108, 100, 100, $color);
        imagefilledrectangle($canvas, 740, 58, 1079, 157, $color);

        if ($logo !== false) {
            $this->copyContained($canvas, $logo, 744, 62, 316, 96);
            $this->destroy($logo);

            return;
        }

        $size = 28;
        while ($size > 8 && $this->textWidth($company->name, $size) > 310) {
            $size--;
        }
        $x = 902 - (int) ($this->textWidth($company->name, $size) / 2);
        imagettftext($canvas, $size, 0, $x, 108 + (int) ($size / 2), 0xFFFFFF, $this->font(), $company->name);
    }

    private function drawHeadline(\GdImage $canvas, string $text, bool $fullCard = false): void
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        // GD measures type in points. At 33 pt the cap height is about 39 px.
        for ($size = $fullCard ? 62 : 33; ; $size--) {
            $lines = $this->wrap($text, $size, 890);
            $leading = (int) round($size * 1.84);
            if (count($lines) * $leading <= ($fullCard ? 600 : 266) || $size === 12) {
                break;
            }
        }

        $firstBaseline = $fullCard
            ? 565 + (int) round($size * 0.55 - (count($lines) - 1) * $leading / 2)
            : 1004 - (count($lines) - 1) * $leading;
        $shadow = imagecolorallocatealpha($canvas, 0, 0, 0, 61);
        foreach ($lines as $index => $line) {
            $x = ($fullCard ? 1000 : 1055) - $this->textWidth($line, $size);
            $y = $firstBaseline + $index * $leading;
            imagettftext($canvas, $size, 0, $x + 7, $y + 6, $shadow, $this->font(), $line);
            imagettftext($canvas, $size, 0, $x, $y, 0xFFFFFF, $this->font(), $line);
        }
    }

    /** @return array<int, string> */
    private function wrap(string $text, int $fontSize, int $maxWidth): array
    {
        $lines = [];
        $line = '';
        foreach (explode(' ', $text) as $word) {
            $candidate = trim($line.' '.$word);
            if ($this->textWidth($candidate, $fontSize) <= $maxWidth) {
                $line = $candidate;

                continue;
            }
            if ($line !== '') {
                $lines[] = $line;
            }
            $line = $word;
            if ($this->textWidth($line, $fontSize) > $maxWidth) {
                $line = '';
                foreach (mb_str_split($word) as $character) {
                    if ($this->textWidth($line.$character, $fontSize) > $maxWidth) {
                        $lines[] = $line;
                        $line = '';
                    }
                    $line .= $character;
                }
            }
        }
        $lines[] = $line;

        return $lines;
    }

    private function textWidth(string $text, int $fontSize): int
    {
        return imagettfbbox($fontSize, 0, $this->font(), $text)[2];
    }

    private function font(): string
    {
        return resource_path('fonts/Anton-Regular.ttf');
    }

    private function copyContained(\GdImage $canvas, \GdImage $source, int $x, int $y, int $maxWidth, int $maxHeight): void
    {
        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);
        $scale = min($maxWidth / $sourceWidth, $maxHeight / $sourceHeight);
        $width = max(1, (int) round($sourceWidth * $scale));
        $height = max(1, (int) round($sourceHeight * $scale));
        $targetX = $x + (int) floor(($maxWidth - $width) / 2);
        $targetY = $y + (int) floor(($maxHeight - $height) / 2);

        imagecopyresampled($canvas, $source, $targetX, $targetY, 0, 0, $width, $height, $sourceWidth, $sourceHeight);
    }

    private function destroy(\GdImage $image): void
    {
        if (PHP_VERSION_ID < 80500) {
            imagedestroy($image);
        }
    }
}
