<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Publication;
use App\Models\Scheduler;
use App\Models\WordPressSite;
use App\Services\PublicationService;
use App\Support\PublicationErrorMessage;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Throwable;

class QuickPostController extends Controller
{
    public function __construct(
        private readonly PublicationService $publicationService,
    ) {}

    public function index(): View
    {
        return view('admin.quick-posts.index', [
            'tasks' => Scheduler::query()
                ->select([
                    'id', 'user_id', 'ai_article_id', 'source_post_id', 'type', 'status',
                    'step', 'progress', 'payload', 'last_error', 'created_at',
                ])
                ->with([
                    'user:id,name',
                    'article:id,title',
                    'article.images:id,ai_article_id,type,status,file_path,mime_type',
                    'article.publications:id,ai_article_id,wordpress_site_id,status,remote_url,error_message',
                    'article.publications.wordpressSite:id,name,type',
                    'sourcePost:id,title',
                ])
                ->where('type', Scheduler::TYPE_QUICK_POST)
                ->latest()
                ->paginate(50),
        ]);
    }

    public function retryPublication(Request $request, Publication $publication): RedirectResponse
    {
        Gate::authorize('update', $publication);

        $task = Scheduler::query()
            ->where('type', Scheduler::TYPE_QUICK_POST)
            ->where('ai_article_id', $publication->ai_article_id)
            ->first();

        abort_unless($task && ($request->user()->isAdmin() || $task->user_id === $request->user()->id), 403);

        if ($publication->status !== Publication::STATUS_FAILED) {
            return back()->with('warning', 'Sólo se pueden reintentar destinos con error.');
        }

        $publication->load(['wordpressSite', 'aiArticle.images', 'aiImage']);
        $destination = $publication->wordpressSite;

        if (! $destination || ! $publication->aiArticle) {
            return back()->with('warning', 'No se encontró la publicación o su destino para reintentarla.');
        }

        if (! $destination->active || $destination->status !== WordPressSite::STATUS_ACTIVE) {
            return back()->with('warning', "{$destination->name} está pausado o inactivo. Actívalo antes de reintentar.");
        }

        try {
            $result = $this->publicationService->publishNow(
                $destination,
                $publication->aiArticle,
                $publication->aiImage,
            );
        } catch (Throwable $exception) {
            return back()->with('warning', 'No se pudo iniciar el reintento: '.PublicationErrorMessage::describe(
                $exception->getMessage(),
                $destination,
            ));
        }

        if ($result->isSuccessful()) {
            return back()->with('status', "Publicado correctamente en {$destination->name}.");
        }

        return back()->with('warning', 'El reintento no se completó: '.PublicationErrorMessage::describe(
            $result->error_message,
            $destination,
        ));
    }
}
