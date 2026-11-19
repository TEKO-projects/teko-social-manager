<?php

namespace App\Http\Controllers;

use App\Models\ScheduledPost;
use App\Services\MetaApiService;
use App\Services\PostingPlanner;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

class ScheduledPostController extends Controller
{
    public function __construct(protected MetaApiService $meta) {}

    public function index(): \Illuminate\Http\JsonResponse
    {
        $posts = ScheduledPost::orderByRaw('feed_position is null')
            ->orderBy('feed_position')
            ->orderBy('scheduled_at')
            ->get();
        return response()->json($posts);
    }

    public function store(Request $request): \Illuminate\Http\JsonResponse
    {
        $isDraft = $request->input('status') === 'draft';

        $data = $request->validate([
            'platform'      => 'required|in:instagram,facebook,both',
            'type'          => 'required|in:photo,reel,carousel,text',
            'caption'       => 'nullable|string',
            'media_urls'    => 'nullable|array',
            'media_urls.*'  => 'url',
            'status'        => 'sometimes|in:pending,draft',
            'campaign_id'   => 'nullable|exists:campaigns,id',
            'feed_position' => 'nullable|integer',
            'scheduled_at'  => ($isDraft ? 'nullable' : 'required') . '|date|after:' . now()->subMinutes(5)->toDateTimeString(),
        ]);

        // Los borradores del planificador no necesitan credenciales hasta que se programan.
        if (!$isDraft && ($error = $this->attachCredentials($request, $data))) {
            return response()->json(['error' => $error], 422);
        }

        $post = ScheduledPost::create($data);

        return response()->json($post, 201);
    }

    public function update(Request $request, ScheduledPost $scheduledPost): \Illuminate\Http\JsonResponse
    {
        if ($scheduledPost->status === 'published') {
            return response()->json(['error' => 'No se puede editar un post ya publicado'], 422);
        }

        $data = $request->validate([
            'platform'      => 'sometimes|in:instagram,facebook,both',
            'type'          => 'sometimes|in:photo,reel,carousel,text',
            'caption'       => 'nullable|string',
            'media_urls'    => 'nullable|array',
            'media_urls.*'  => 'url',
            'status'        => 'sometimes|in:pending,draft',
            'campaign_id'   => 'nullable|exists:campaigns,id',
            'scheduled_at'  => 'nullable|date',
        ]);

        $scheduledPost->fill($data);

        if ($scheduledPost->status !== 'draft') {
            if (!$scheduledPost->scheduled_at) {
                return response()->json(['error' => 'Asigna una fecha antes de programar el post.'], 422);
            }
            // Pasar de borrador (o fallido) a programado: refrescar credenciales.
            $creds = ['platform' => $scheduledPost->platform];
            if ($error = $this->attachCredentials($request, $creds)) {
                return response()->json(['error' => $error], 422);
            }
            unset($creds['platform']);
            $scheduledPost->fill($creds + ['status' => 'pending', 'error_message' => null, 'attempts' => 0, 'retry_at' => null]);
        }

        $scheduledPost->save();

        return response()->json($scheduledPost);
    }

    /** Reparte borradores en el calendario: días permitidos × horas (fijas o las mejores de tu audiencia). */
    public function autoSchedule(Request $request): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate([
            'post_ids'       => 'nullable|array|max:200',
            'post_ids.*'     => 'integer',
            'campaign_id'    => 'nullable|integer',
            'start_date'     => 'nullable|date',
            'times'          => 'nullable|array|min:1|max:6',
            'times.*'        => ['string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'best_times'     => 'boolean',
            'days_of_week'   => 'nullable|array|min:1',
            'days_of_week.*' => 'integer|between:0,6',
            'timezone'       => 'nullable|timezone:all',
            'dry_run'        => 'boolean',
        ]);
        $tz = $data['timezone'] ?? 'America/Santo_Domingo';

        // Por defecto: los borradores con imagen (de la campaña, si se indica), en el orden del feed.
        $query = ScheduledPost::query();
        if (!empty($data['post_ids'])) {
            $posts = $query->whereIn('id', $data['post_ids'])->get()->sortBy(fn ($p) => array_search($p->id, $data['post_ids']))->values();
            if ($posts->count() !== count(array_unique($data['post_ids']))) {
                return response()->json(['error' => 'Algún post no existe.'], 422);
            }
        } else {
            $posts = $query->where('status', 'draft')
                ->when($data['campaign_id'] ?? null, fn ($q, $c) => $q->where('campaign_id', $c))
                ->orderByRaw('feed_position is null')->orderBy('feed_position')->orderBy('id')->get();
        }

        $problems = $posts->map(fn ($p) => match (true) {
            $p->status === 'published' => "El post #{$p->id} ya está publicado.",
            empty($p->media_urls) && $p->type !== 'text' => "El post #{$p->id} no tiene imagen.",
            $p->type === 'carousel' && count($p->media_urls ?? []) < 2 => "El carrusel #{$p->id} necesita al menos 2 láminas.",
            default => null,
        })->filter()->values();
        if ($problems->isNotEmpty()) {
            return response()->json(['error' => $problems->first(), 'problems' => $problems], 422);
        }
        if ($posts->isEmpty()) {
            return response()->json(['plan' => [], 'times' => [], 'note' => 'No hay borradores con imagen para programar.']);
        }

        $times = $data['times'] ?? ['10:00', '19:00'];
        $source = 'manual';
        if (!empty($data['best_times'])) {
            $ig = auth('sanctum')->user()?->socialCredential('instagram');
            $best = $ig ? PostingPlanner::bestHours($this->meta->getInstagramOnlineFollowers($ig->meta_user_id, $ig->access_token), $tz) : [];
            [$times, $source] = $best ? [$best, 'audience'] : [$times, 'default'];
        }

        $slots = PostingPlanner::slots(
            $posts->count(),
            CarbonImmutable::parse($data['start_date'] ?? now($tz)->addDay()->toDateString(), $tz)->startOfDay(),
            $times,
            $data['days_of_week'] ?? [0, 1, 2, 3, 4, 5, 6],
            CarbonImmutable::now($tz)->addMinutes(10),
        );
        $plan = $posts->values()->map(fn ($p, $i) => ['id' => $p->id, 'scheduled_at' => $slots[$i]->toIso8601String()]);

        if (empty($data['dry_run'])) {
            foreach ($posts->values() as $i => $post) {
                $creds = ['platform' => $post->platform];
                if ($error = $this->attachCredentials($request, $creds)) {
                    return response()->json(['error' => $error], 422);
                }
                unset($creds['platform']);
                $post->fill($creds + ['scheduled_at' => $slots[$i], 'status' => 'pending', 'error_message' => null, 'attempts' => 0, 'retry_at' => null])->save();
            }
        }

        return response()->json(['plan' => $plan, 'times' => $times, 'times_source' => $source, 'dry_run' => !empty($data['dry_run'])]);
    }

    public function reorder(Request $request): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate([
            'ids'   => 'required|array',
            'ids.*' => 'integer|exists:scheduled_posts,id',
        ]);

        // ids llega en orden de feed: el primero es el post más reciente (arriba a la izquierda).
        \DB::transaction(function () use ($data) {
            foreach (array_values($data['ids']) as $i => $id) {
                ScheduledPost::where('id', $id)->update(['feed_position' => $i]);
            }
        });

        return response()->json(['success' => true]);
    }

    public function duplicate(ScheduledPost $scheduledPost): \Illuminate\Http\JsonResponse
    {
        $copy = $scheduledPost->replicate([
            'scheduled_at',
            'status',
            'error_message',
            'meta_post_id',
            'ig_token',
            'ig_user_id',
            'fb_token',
            'fb_page_id',
            'feed_position',
        ]);
        $copy->status = 'draft';
        $copy->scheduled_at = null;
        $copy->feed_position = null;
        $copy->save();

        return response()->json($copy, 201);
    }

    /** Rellena tokens de Meta en $data; devuelve un mensaje de error si faltan. */
    private function attachCredentials(Request $request, array &$data): ?string
    {
        // Priority 1: Sanctum authenticated user → read from social_credentials DB
        // Priority 2: Legacy header tokens (backward compat)
        $user = auth('sanctum')->user();

        if ($user) {
            $user->load('socialCredentials');
            $ig = $user->socialCredential('instagram');
            $fb = $user->socialCredential('facebook');

            $data['ig_token']   = $ig?->access_token;
            $data['ig_user_id'] = $ig?->meta_user_id;
            $data['fb_token']   = $fb?->access_token;
            $data['fb_page_id'] = $fb?->meta_user_id;
        } else {
            $data['ig_token']   = $request->header('X-IG-Token');
            $data['ig_user_id'] = $request->header('X-IG-User-Id');
            $data['fb_token']   = $request->header('X-FB-Token');
            $data['fb_page_id'] = $request->header('X-FB-Page-Id');
        }

        $needsIg = in_array($data['platform'], ['instagram', 'both']);
        $needsFb = in_array($data['platform'], ['facebook', 'both']);

        if ($needsIg && (empty($data['ig_token']) || empty($data['ig_user_id']))) {
            return 'No hay credenciales de Instagram. Reconecta tu cuenta.';
        }

        if ($needsFb && empty($data['fb_token'])) {
            return 'No hay credenciales de Facebook. Reconecta tu cuenta.';
        }

        return null;
    }

    public function destroy(ScheduledPost $scheduledPost): \Illuminate\Http\JsonResponse
    {
        if ($scheduledPost->status === 'published') {
            return response()->json(['error' => 'No se puede eliminar un post ya publicado'], 422);
        }
        $scheduledPost->delete();
        return response()->json(['success' => true]);
    }

    public function publish(ScheduledPost $scheduledPost): \Illuminate\Http\JsonResponse
    {
        if ($scheduledPost->status === 'published') {
            return response()->json(['error' => 'Ya fue publicado'], 422);
        }
        if ($scheduledPost->status === 'draft') {
            return response()->json(['error' => 'Programa el borrador antes de publicarlo.'], 422);
        }

        try {
            $this->publishNow($scheduledPost);
            return response()->json(['success' => true, 'post' => $scheduledPost->fresh()]);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    public function publishNow(ScheduledPost $post, bool $retry = false): void
    {
        $igToken  = $post->ig_token;
        $igUserId = $post->ig_user_id;
        $fbToken  = $post->fb_token;
        $fbPageId = $post->fb_page_id;
        $caption  = (string) $post->caption;
        $urls     = $post->media_urls ?? [];

        $published = false;

        try {
            if (in_array($post->platform, ['instagram', 'both'])) {
                if (!$igToken || !$igUserId) {
                    throw new \RuntimeException('Faltan credenciales de Instagram. Elimina y vuelve a programar este post.');
                }

                match ($post->type) {
                    'photo'    => $this->meta->publishPhoto($igUserId, $igToken, $urls[0] ?? '', $caption),
                    'reel'     => $this->meta->publishReel($igUserId, $igToken, $urls[0] ?? '', $caption),
                    'carousel' => $this->meta->publishCarousel($igUserId, $igToken, $urls, $caption),
                    default    => null,
                };

                $published = true;
            }

            if (in_array($post->platform, ['facebook', 'both'])) {
                if (!$fbToken || !$fbPageId) {
                    throw new \RuntimeException('Faltan credenciales de Facebook. Elimina y vuelve a programar este post.');
                }

                if ($post->type === 'text') {
                    $this->meta->publishPagePost($fbPageId, $fbToken, $caption);
                } else {
                    $this->meta->publishPagePhoto($fbPageId, $fbToken, $urls[0] ?? '', $caption);
                }

                $published = true;
            }

            if (!$published) {
                throw new \RuntimeException('No se encontraron plataformas válidas para publicar.');
            }

            $post->update(['status' => 'published', 'error_message' => null, 'retry_at' => null]);
        } catch (\Throwable $e) {
            // En el publicador automático, un fallo temporal se reintenta con espera creciente antes de darlo por fallido.
            $attempts = (int) $post->attempts; // null en un modelo recién creado que aún no se ha releído
            if ($retry && $attempts < PostingPlanner::MAX_RETRIES && PostingPlanner::isTransient($e->getMessage())) {
                $post->update([
                    'status' => 'pending',
                    'error_message' => null,
                    'attempts' => $attempts + 1,
                    'retry_at' => now()->addMinutes(PostingPlanner::BACKOFF_MINUTES[$attempts]),
                ]);
                throw $e;
            }
            $prefix = $attempts > 0 ? 'Falló tras ' . ($attempts + 1) . ' intentos: ' : '';
            $post->update(['status' => 'failed', 'error_message' => $prefix . $e->getMessage(), 'retry_at' => null]);
            throw $e;
        }
    }
}
