<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\FacebookController;
use App\Http\Controllers\InstagramController;
use App\Http\Controllers\MessagesController;
use App\Http\Controllers\ScheduledPostController;
use App\Http\Controllers\McpController;
use App\Http\Controllers\PasskeyController;
use App\Http\Controllers\StorageController;
use App\Http\Controllers\SystemAuthController;
use App\Http\Controllers\UploadController;
use App\Http\Controllers\WhatsappController;
use App\Http\Controllers\WorkspaceController;
use App\Http\Controllers\CampaignController;
use Illuminate\Support\Facades\Route;

// Auth (no middleware required — Sanctum optional inside methods)
Route::get('/auth/status', [AuthController::class, 'status']);
Route::get('/auth/me', [AuthController::class, 'me']);
Route::post('/auth/logout', [AuthController::class, 'logout']);
Route::post('/auth/disconnect', [AuthController::class, 'disconnectSocial']);

// System auth (email/password)
Route::post('/auth/system/register', [SystemAuthController::class, 'register']);
Route::post('/auth/system/login', [SystemAuthController::class, 'login']);
Route::post('/auth/passkey/login-options', [PasskeyController::class, 'loginOptions'])->middleware('throttle:20,1');
Route::post('/auth/passkey/login', [PasskeyController::class, 'loginVerify'])->middleware('throttle:10,1');
Route::post('/auth/system/forgot-password', [SystemAuthController::class, 'forgotPassword']);
Route::post('/auth/system/reset-password', [SystemAuthController::class, 'resetPassword']);
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/auth/system/me', [SystemAuthController::class, 'me']);
    Route::post('/auth/system/logout', [SystemAuthController::class, 'logout']);
    Route::get('/auth/passkeys', [PasskeyController::class, 'index']);
    Route::post('/auth/passkeys/options', [PasskeyController::class, 'registerOptions']);
    Route::post('/auth/passkeys', [PasskeyController::class, 'registerVerify']);
    Route::delete('/auth/passkeys/{passkey}', [PasskeyController::class, 'destroy']);
    Route::patch('/auth/system/profile', [SystemAuthController::class, 'updateProfile']);
    Route::patch('/auth/system/email', [SystemAuthController::class, 'updateEmail']);
    Route::patch('/auth/system/password', [SystemAuthController::class, 'updatePassword']);

    Route::get('/whatsapp/bot', [WhatsappController::class, 'show']);
    Route::put('/whatsapp/connection', [WhatsappController::class, 'connect']);
    Route::delete('/whatsapp/connection', [WhatsappController::class, 'disconnect']);
    Route::put('/whatsapp/bot', [WhatsappController::class, 'updateBot']);
    Route::post('/whatsapp/bot/simulate', [WhatsappController::class, 'simulate']);
    Route::post('/whatsapp/rules', [WhatsappController::class, 'storeRule']);
    Route::patch('/whatsapp/rules/{rule}', [WhatsappController::class, 'updateRule']);
    Route::delete('/whatsapp/rules/{rule}', [WhatsappController::class, 'destroyRule']);
    Route::post('/whatsapp/rules/template', [WhatsappController::class, 'applyTemplate']);
    Route::get('/whatsapp/conversations', [WhatsappController::class, 'conversations']);
    Route::get('/whatsapp/conversations/{contact}', [WhatsappController::class, 'messages']);
    Route::post('/whatsapp/conversations/{contact}/reply', [WhatsappController::class, 'reply'])->middleware('throttle:60,1');
    Route::post('/whatsapp/conversations/{contact}/resume', [WhatsappController::class, 'resume']);
    Route::get('/mcp/tokens', [McpController::class, 'tokens']);
    Route::post('/mcp/tokens', [McpController::class, 'createToken']);
    Route::delete('/mcp/tokens/{id}', [McpController::class, 'revokeToken']);
    Route::get('/storage/usage', [StorageController::class, 'usage']);
    Route::get('/workspace/dashboard', [WorkspaceController::class, 'dashboard']);
    Route::get('/workspace/planner/meta', [WorkspaceController::class, 'plannerMeta']);
    Route::get('/workspace/social/meta', [WorkspaceController::class, 'socialMeta']);
    Route::get('/workspace/inbox', [WorkspaceController::class, 'inbox']);
    Route::post('/workspace/inbox/templates', [WorkspaceController::class, 'addTemplate']);

    Route::get('/messages/conversations', [MessagesController::class, 'conversations']);
    Route::get('/messages/{conversationId}', [MessagesController::class, 'messages']);
    Route::post('/messages/send', [MessagesController::class, 'send']);
    Route::get('/workspace/automations', [WorkspaceController::class, 'automations']);
    Route::patch('/workspace/automations/{automationRule}/toggle', [WorkspaceController::class, 'toggleAutomation']);
    Route::put('/workspace/automations/{automationRule}/keywords', [WorkspaceController::class, 'updateAutomationKeywords']);
});

// File upload & serve
Route::post('/upload', [UploadController::class, 'upload'])->middleware('auth:sanctum');
Route::get('/uploads/{filename}', [UploadController::class, 'serve'])->where('filename', '[a-zA-Z0-9\-\.]+');

// Instagram
Route::prefix('instagram')->middleware('social:instagram')->group(function () {
    Route::get('/profile', [InstagramController::class, 'profile']);
    Route::get('/media', [InstagramController::class, 'media']);
    Route::get('/insights', [InstagramController::class, 'insights']);
    Route::get('/audience', [InstagramController::class, 'audience']);
    Route::get('/online-followers', [InstagramController::class, 'onlineFollowers']);
    Route::get('/debug-audience', [InstagramController::class, 'debugAudience']);
    Route::get('/debug-conversations', [InstagramController::class, 'debugConversations']);
    Route::get('/media/{mediaId}/insights', [InstagramController::class, 'mediaInsights']);

    Route::post('/publish/photo', [InstagramController::class, 'publishPhoto']);
    Route::post('/publish/reel', [InstagramController::class, 'publishReel']);
    Route::post('/publish/carousel', [InstagramController::class, 'publishCarousel']);

    Route::get('/media/{mediaId}/comments', [InstagramController::class, 'comments']);
    Route::post('/media/{mediaId}/comments/reply', [InstagramController::class, 'replyToComment']);
    Route::post('/comments/{commentId}/hide', [InstagramController::class, 'hideComment']);
    Route::delete('/comments/{commentId}', [InstagramController::class, 'deleteComment']);

    // Messaging / Inbox
    Route::get('/conversations', [InstagramController::class, 'conversations']);
    Route::get('/conversations/{conversationId}/messages', [InstagramController::class, 'conversationMessages']);
    Route::post('/messages/send', [InstagramController::class, 'sendMessage']);
});

// Facebook
Route::prefix('facebook')->middleware('social:facebook')->group(function () {
    Route::get('/pages', [FacebookController::class, 'pages']);
    Route::get('/page', [FacebookController::class, 'pageInfo']);
    Route::get('/page/posts', [FacebookController::class, 'posts']);
    Route::get('/page/insights', [FacebookController::class, 'insights']);

    Route::post('/page/publish', [FacebookController::class, 'publishPost']);
    Route::post('/page/publish/photo', [FacebookController::class, 'publishPhoto']);

    Route::delete('/posts/{postId}', [FacebookController::class, 'deletePost']);
    Route::patch('/posts/{postId}', [FacebookController::class, 'updatePost']);
});

// Scheduled posts y campañas (requieren sesión)
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/scheduled-posts', [ScheduledPostController::class, 'index']);
    Route::post('/scheduled-posts', [ScheduledPostController::class, 'store']);
    Route::post('/scheduled-posts/auto-schedule', [ScheduledPostController::class, 'autoSchedule']);
    Route::post('/scheduled-posts/reorder', [ScheduledPostController::class, 'reorder']);
    Route::post('/scheduled-posts/{scheduledPost}/duplicate', [ScheduledPostController::class, 'duplicate']);
    Route::patch('/scheduled-posts/{scheduledPost}', [ScheduledPostController::class, 'update']);
    Route::delete('/scheduled-posts/{scheduledPost}', [ScheduledPostController::class, 'destroy']);
    Route::post('/scheduled-posts/{scheduledPost}/publish', [ScheduledPostController::class, 'publish']);

    // Campañas (agrupan posts del planificador de feed)
    Route::get('/campaigns', [CampaignController::class, 'index']);
    Route::post('/campaigns', [CampaignController::class, 'store']);
    Route::patch('/campaigns/{campaign}', [CampaignController::class, 'update']);
    Route::delete('/campaigns/{campaign}', [CampaignController::class, 'destroy']);
});


// Servidor MCP (Model Context Protocol): Claude u otra IA gestiona el sistema con un token personal.
Route::post('/mcp', [McpController::class, 'handle'])->middleware(['auth:sanctum', 'throttle:120,1']);
Route::get('/mcp', fn () => response()->json(['error' => 'Usa POST (MCP Streamable HTTP).'], 405));

// Webhook de WhatsApp (público; el POST se valida con la firma de Meta).
Route::get('/whatsapp/webhook', [WhatsappController::class, 'verify']);
Route::post('/whatsapp/webhook', [WhatsappController::class, 'receive'])->middleware('throttle:600,1');
