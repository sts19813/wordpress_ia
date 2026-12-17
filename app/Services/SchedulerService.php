<?php

namespace App\Services;

use App\Jobs\CaptureQuickPost;
use App\Jobs\GenerateAiArticle;
use App\Jobs\GenerateAiImage;
use App\Jobs\GenerateSourceArticle;
use App\Jobs\PublishQuickPost;
use App\Jobs\ScanSourceSite;
use App\Models\AiArticle;
use App\Models\AiPromptProfile;
use App\Models\Scheduler;
use App\Models\SourcePost;
use App\Models\User;
use Illuminate\Support\Carbon;

class SchedulerService
{
    /**
     * @param  array<int, int>  $sourcePostIds
     */
    public function createArticleTask(User $user, AiPromptProfile $profile, array $sourcePostIds): Scheduler
    {
        $task = Scheduler::query()->create([
            'user_id' => $user->id,
            'type' => Scheduler::TYPE_AI_ARTICLE,
            'name' => 'Generar borrador con IA',
            'status' => Scheduler::STATUS_QUEUED,
            'step' => 'Esperando un procesador de cola',
            'progress' => 0,
            'max_attempts' => 3,
            'payload' => [
                'profile_id' => $profile->id,
                'source_post_ids' => array_values($sourcePostIds),
                'generate_image' => (bool) $profile->generate_image,
            ],
            'events' => [],
        ]);

        $this->addEvent($task, 'info', 'Solicitud recibida y añadida a la cola.');

        GenerateAiArticle::dispatch($task->id)->onQueue('ai-text');

        return $task->fresh();
    }

    public function createQuickPostTask(
        User $user,
        AiPromptProfile $profile,
        string $url,
        ?string $imageMode = null,
        array $publicationProfileIds = [],
        ?int $companyId = null,
        bool $requiresReview = false,
        array $companyIds = [],
    ): Scheduler {
        $imageMode ??= $profile->generate_image ? 'generate' : 'original';
        $imageMode = in_array($imageMode, ['generate', 'original'], true) ? $imageMode : 'generate';
        $publicationProfileIds = array_values(array_unique(array_map('intval', $publicationProfileIds)));
        $companyIds = array_values(array_unique(array_map('intval', $companyIds)));

        $task = Scheduler::query()->create([
            'user_id' => $user->id,
            'type' => Scheduler::TYPE_QUICK_POST,
            'name' => 'Capturar y recrear post social',
            'status' => Scheduler::STATUS_QUEUED,
            'step' => 'Esperando captura de la publicación',
            'progress' => 0,
            'max_attempts' => 3,
            'payload' => [
                'url' => $url,
                'profile_id' => $profile->id,
                'source_post_ids' => [],
                'image_mode' => $imageMode,
                'generate_image' => $imageMode === 'generate',
                'company_id' => $companyId,
                'company_ids' => $companyIds,
                'publication_profile_ids' => $publicationProfileIds,
                'requires_review' => $requiresReview,
                'review_approved' => false,
                'publication_ready' => false,
            ],
            'events' => [],
        ]);

        $this->addEvent($task, 'info', 'URL recibida y añadida a la cola de captura social.');
        CaptureQuickPost::dispatch($task->id)->onQueue('social-capture');

        return $task->fresh();
    }

    /**
     * @param  array<int, int>  $publicationProfileIds
     * @param  array<int, int>  $companyIds
     */
    public function createManualPostTask(
        User $user,
        AiPromptProfile $profile,
        SourcePost $sourcePost,
        array $publicationProfileIds = [],
        array $companyIds = [],
        bool $requiresReview = true,
        bool $generateImageIfMissing = false,
        bool $socialTemplate = false,
        ?string $socialTemplateText = null,
    ): Scheduler {
        $publicationProfileIds = array_values(array_unique(array_map('intval', $publicationProfileIds)));
        $companyIds = array_values(array_unique(array_map('intval', $companyIds)));
        $hasOriginalImages = $sourcePost->media()->exists();
        $imageMode = $hasOriginalImages ? 'original' : ($generateImageIfMissing ? 'generate' : 'none');

        $task = Scheduler::query()->create([
            'user_id' => $user->id,
            'source_post_id' => $sourcePost->id,
            'type' => Scheduler::TYPE_QUICK_POST,
            'name' => 'Generar post',
            'status' => Scheduler::STATUS_QUEUED,
            'step' => 'Texto recibido; IA en cola',
            'progress' => 35,
            'max_attempts' => 3,
            'payload' => [
                'profile_id' => $profile->id,
                'source_post_ids' => [$sourcePost->id],
                'origin' => 'manual_post',
                'image_mode' => $imageMode,
                'generate_image' => ! $hasOriginalImages && $generateImageIfMissing,
                'social_template' => $socialTemplate,
                'social_template_text' => $socialTemplateText,
                'company_id' => count($companyIds) === 1 ? $companyIds[0] : null,
                'company_ids' => $companyIds,
                'publication_profile_ids' => $publicationProfileIds,
                'requires_review' => $requiresReview,
                'review_approved' => false,
                'publication_ready' => false,
            ],
            'events' => [],
        ]);

        $this->addEvent($task, 'info', 'Texto recibido y añadido a la cola de generación.');
        GenerateAiArticle::dispatch($task->id)->onQueue('ai-text');

        return $task->fresh();
    }

    /**
     * Queues content supplied by the user without sending it to the AI writer.
     *
     * @param  array<int, int>  $publicationProfileIds
     * @param  array<int, int>  $companyIds
     */
    public function createDirectManualPublicationTask(
        User $user,
        SourcePost $sourcePost,
        AiArticle $article,
        array $publicationProfileIds,
        array $companyIds = [],
        ?AiPromptProfile $imageProfile = null,
        ?Carbon $scheduledFor = null,
        bool $socialTemplate = false,
        ?string $socialTemplateText = null,
    ): Scheduler {
        $publicationProfileIds = array_values(array_unique(array_map('intval', $publicationProfileIds)));
        $companyIds = array_values(array_unique(array_map('intval', $companyIds)));

        $generateImage = $scheduledFor === null && ! $sourcePost->media()->exists() && $imageProfile !== null;
        $task = Scheduler::query()->create([
            'user_id' => $user->id,
            'source_post_id' => $sourcePost->id,
            'ai_article_id' => $article->id,
            'type' => Scheduler::TYPE_QUICK_POST,
            'name' => $scheduledFor ? 'Publicación manual programada' : 'Publicar contenido manual',
            'status' => Scheduler::STATUS_QUEUED,
            'step' => $scheduledFor
                ? 'Programado para '.$scheduledFor->format('d/m/Y H:i')
                : ($generateImage ? 'Contenido listo; imagen en cola' : 'Contenido listo; publicación en cola'),
            'progress' => $generateImage ? 70 : 90,
            'max_attempts' => 3,
            'scheduled_for' => $scheduledFor,
            'payload' => [
                'source_post_ids' => [$sourcePost->id],
                'origin' => 'manual_post',
                'publish_as_is' => true,
                'profile_id' => $imageProfile?->id,
                'image_mode' => $sourcePost->media()->exists() ? 'original' : ($generateImage ? 'generate' : 'none'),
                'generate_image' => $generateImage,
                'social_template' => $socialTemplate,
                'social_template_text' => $socialTemplateText,
                'company_id' => count($companyIds) === 1 ? $companyIds[0] : null,
                'company_ids' => $companyIds,
                'publication_profile_ids' => $publicationProfileIds,
                'requires_review' => false,
                'review_approved' => true,
                'publication_ready' => true,
            ],
            'events' => [],
        ]);

        $this->addEvent($task, 'info', 'Contenido manual listo; se omitió la generación de texto con IA.');
        if ($scheduledFor) {
            $this->addEvent($task, 'info', 'La publicación se enviará el '.$scheduledFor->format('d/m/Y H:i').'.');
            PublishQuickPost::dispatch($task->id)
                ->onQueue('publication')
                ->delay($scheduledFor);
        } elseif ($generateImage) {
            $this->addEvent($task, 'info', 'No se cargaron imágenes; se generará una imagen principal antes de publicar.');
            GenerateAiImage::dispatch($task->id)->onQueue('ai-image');
        } else {
            $this->addEvent($task, 'info', 'El post se enviará a '.count($publicationProfileIds).' destino(s).');
            PublishQuickPost::dispatch($task->id)->onQueue('publication');
        }

        return $task->fresh();
    }

    public function approvePublication(Scheduler $task): Scheduler
    {
        $payload = $task->payload ?: [];
        $profileIds = array_values(array_unique(array_map('intval', $payload['publication_profile_ids'] ?? [])));

        if (! $task->article || $task->article->status !== AiArticle::STATUS_DRAFT) {
            throw new \RuntimeException('El borrador aún no está listo para publicar.');
        }

        if ($profileIds === []) {
            throw new \RuntimeException('No seleccionaste destinos de publicación para este post.');
        }

        $task->update([
            'status' => Scheduler::STATUS_QUEUED,
            'step' => 'Publicación aprobada; envío en cola',
            'progress' => 90,
            'last_error' => null,
            'finished_at' => null,
            'payload' => [
                ...$payload,
                'review_approved' => true,
                'publication_ready' => true,
            ],
        ]);
        $this->addEvent($task, 'info', 'El borrador fue aprobado para publicar en '.count($profileIds).' destino(s).');
        PublishQuickPost::dispatch($task->id)->onQueue('publication');

        return $task->fresh();
    }

    /**
     * @param  array<int, int>  $companyIds
     * @param  array<int, int>  $publicationProfileIds
     */
    public function updateReview(Scheduler $task, array $companyIds, array $publicationProfileIds): Scheduler
    {
        $payload = $task->payload ?: [];

        $task->update([
            'payload' => [
                ...$payload,
                'company_id' => count($companyIds) === 1 ? $companyIds[0] : null,
                'company_ids' => $companyIds,
                'publication_profile_ids' => $publicationProfileIds,
                'generate_image' => false,
            ],
        ]);

        return $task->fresh();
    }

    public function completeOrPublish(
        Scheduler $task,
        AiArticle $article,
        string $draftMessage,
        bool $dispatch = true,
    ): Scheduler {
        $payload = $task->payload ?: [];
        $profileIds = array_values(array_unique(array_map('intval', $payload['publication_profile_ids'] ?? [])));

        if ((bool) ($payload['requires_review'] ?? false) && ! (bool) ($payload['review_approved'] ?? false)) {
            $task->update([
                'ai_article_id' => $article->id,
                'status' => Scheduler::STATUS_COMPLETED,
                'step' => 'Borrador listo para revisión',
                'progress' => 100,
                'last_error' => null,
                'finished_at' => now(),
            ]);
            $this->addEvent($task, 'success', 'El borrador quedó listo. Revísalo antes de publicarlo.');

            return $task->fresh();
        }

        if ($profileIds === []) {
            return $this->completed($task, $draftMessage);
        }

        $task->update([
            'ai_article_id' => $article->id,
            'status' => Scheduler::STATUS_QUEUED,
            'step' => 'Contenido listo; publicación en cola',
            'progress' => 90,
            'last_error' => null,
            'payload' => [
                ...$payload,
                'publication_profile_ids' => $profileIds,
                'publication_ready' => true,
            ],
        ]);
        $this->addEvent($task, 'success', $draftMessage);
        $this->addEvent(
            $task,
            'info',
            count($profileIds) === 1
                ? 'El post se enviará al perfil de publicación seleccionado.'
                : 'El post se enviará a '.count($profileIds).' perfiles de publicación.',
        );

        if ($dispatch) {
            PublishQuickPost::dispatch($task->id)->onQueue('publication');
        }

        return $task->fresh();
    }

    public function running(Scheduler $task, string $step, int $progress, int $attempt): Scheduler
    {
        $task->update([
            'status' => Scheduler::STATUS_RUNNING,
            'step' => $step,
            'progress' => $progress,
            'attempts' => $attempt,
            'started_at' => $task->started_at ?: now(),
            'finished_at' => null,
            'last_error' => null,
        ]);
        $this->addEvent($task, 'info', $step.' (intento '.$attempt.'/'.$task->max_attempts.').');

        return $task->fresh();
    }

    public function progress(
        Scheduler $task,
        string $step,
        int $progress,
        string $message,
        string $level = 'info',
    ): Scheduler {
        $task->update([
            'status' => Scheduler::STATUS_RUNNING,
            'step' => $step,
            'progress' => min(99, max(0, $progress)),
            'last_error' => null,
        ]);
        $this->addEvent($task, $level, $message);

        return $task->fresh();
    }

    public function awaitingImage(Scheduler $task, AiArticle $article, bool $dispatch = true): Scheduler
    {
        $task->update([
            'ai_article_id' => $article->id,
            'status' => Scheduler::STATUS_QUEUED,
            'step' => 'Texto listo; imagen en cola',
            'progress' => 70,
        ]);
        $this->addEvent($task, 'success', 'El borrador de texto quedó guardado.');
        $this->addEvent(
            $task,
            'info',
            $dispatch
                ? 'La imagen principal se añadió a una cola independiente.'
                : 'La ejecución manual continuará con la imagen principal.',
        );

        if ($dispatch) {
            GenerateAiImage::dispatch($task->id)->onQueue('ai-image');
        }

        return $task->fresh();
    }

    public function completed(Scheduler $task, string $message = 'Proceso completado correctamente.'): Scheduler
    {
        $task->update([
            'status' => Scheduler::STATUS_COMPLETED,
            'step' => 'Finalizado',
            'progress' => 100,
            'last_error' => null,
            'finished_at' => now(),
        ]);
        $this->addEvent($task, 'success', $message);

        return $task->fresh();
    }

    public function retrying(Scheduler $task, string $message): Scheduler
    {
        $task->update([
            'status' => Scheduler::STATUS_QUEUED,
            'step' => 'Esperando reintento automático',
            'last_error' => $message,
        ]);
        $this->addEvent($task, 'warning', 'El intento falló; la cola volverá a intentarlo: '.$message);

        return $task->fresh();
    }

    public function failed(Scheduler $task, string $message): Scheduler
    {
        $task->update([
            'status' => Scheduler::STATUS_FAILED,
            'step' => 'Proceso detenido',
            'last_error' => $message,
            'finished_at' => now(),
        ]);
        $this->addEvent($task, 'error', $message);

        return $task->fresh();
    }

    public function retry(Scheduler $task): Scheduler
    {
        $task->update([
            'status' => Scheduler::STATUS_QUEUED,
            'step' => 'Reintento manual en cola',
            'progress' => $task->article?->status === AiArticle::STATUS_DRAFT
                ? 70
                : ($task->type === Scheduler::TYPE_QUICK_POST && $task->source_post_id ? 35 : 0),
            'attempts' => 0,
            'last_error' => null,
            'started_at' => null,
            'finished_at' => null,
        ]);
        $this->addEvent($task, 'info', 'Se solicitó un reintento manual.');

        $this->dispatchTask($task);

        return $task->fresh();
    }

    public function requestExecution(Scheduler $task): Scheduler
    {
        $task->load('article.images');
        $this->addEvent($task, 'info', 'Ejecución solicitada desde el programador; continuará en segundo plano.');
        $this->dispatchTask($task);

        return $task->fresh(['article.images']);
    }

    public function addEvent(Scheduler $task, string $level, string $message): void
    {
        $events = $task->events ?: [];
        $events[] = [
            'at' => now()->toIso8601String(),
            'level' => $level,
            'message' => $message,
        ];

        $task->update(['events' => array_slice($events, -30)]);
    }

    private function shouldGenerateImage(Scheduler $task): bool
    {
        return $task->article?->status === AiArticle::STATUS_DRAFT
            && (bool) ($task->payload['generate_image'] ?? false);
    }

    private function dispatchTask(Scheduler $task): void
    {
        if ($task->type === Scheduler::TYPE_SOURCE_SCAN) {
            ScanSourceSite::dispatch($task->id, (int) $task->source_site_id)->onQueue('source-pipeline');

            return;
        }

        if ($task->type === Scheduler::TYPE_SOURCE_ARTICLE) {
            GenerateSourceArticle::dispatch($task->id, (int) $task->source_site_id)->onQueue('source-pipeline');

            return;
        }

        if ($task->type === Scheduler::TYPE_QUICK_POST && ! $task->source_post_id) {
            CaptureQuickPost::dispatch($task->id)->onQueue('social-capture');

            return;
        }

        if ($this->shouldPublish($task)) {
            PublishQuickPost::dispatch($task->id)->onQueue('publication');
        } elseif ($task->article?->status === AiArticle::STATUS_DRAFT && ($task->payload['generate_image'] ?? false)) {
            GenerateAiImage::dispatch($task->id)->onQueue('ai-image');
        } else {
            GenerateAiArticle::dispatch($task->id)->onQueue('ai-text');
        }
    }

    private function shouldPublish(Scheduler $task): bool
    {
        return $task->article?->status === AiArticle::STATUS_DRAFT
            && (bool) ($task->payload['publication_ready'] ?? false);
    }
}
