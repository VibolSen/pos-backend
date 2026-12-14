<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\MinioMediaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class UploadController extends Controller
{
    public function uploadMyAvatar(Request $request)
    {
        $request->validate([
            'file' => 'required|file|mimes:jpg,jpeg,png,webp|max:5120',
        ]);

        $user = $request->user();
        $oldAvatar = $user->avatar_url ?? null;

        try {
            $result = MinioMediaService::uploadImage($request->file('file'), 'avatars');
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'MinIO upload failed. Ensure MinIO server is running. (' . $e->getMessage() . ')',
            ], 502);
        }

        $user->forceFill(['avatar_url' => $result['url']])->save();

        if ($oldAvatar && $oldAvatar !== $result['url']) {
            MinioMediaService::deleteByUrlOrKey($oldAvatar);
        }

        AuditLogger::log($request, 'profile.avatar_updated', 'user', $user->id, "Uploaded profile avatar {$result['key']}");

        return response()->json([
            'status' => 'success',
            'message' => 'Profile photo updated.',
            'data' => [
                'avatar_url' => $result['url'],
                'key' => $result['key'],
            ],
        ], 201);
    }

    public function deleteMyAvatar(Request $request)
    {
        $user = $request->user();
        $oldAvatar = $user->avatar_url ?? null;

        $user->forceFill(['avatar_url' => null])->save();

        if ($oldAvatar) {
            MinioMediaService::deleteByUrlOrKey($oldAvatar);
        }

        AuditLogger::log($request, 'profile.avatar_deleted', 'user', $user->id, 'Removed profile avatar');

        return response()->json([
            'status' => 'success',
            'message' => 'Profile photo removed.',
            'data' => ['avatar_url' => null],
        ]);
    }

    public function uploadImage(Request $request)
    {
        $validated = $request->validate([
            'file' => 'required|file|mimes:jpg,jpeg,png,webp|max:5120',
            'folder' => 'required|in:products,brands,logos,khqr,avatars',
        ]);

        try {
            $result = MinioMediaService::uploadImage(
                $request->file('file'),
                $validated['folder']
            );
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'MinIO upload failed. Ensure MinIO server is running and bucket exists. (' . $e->getMessage() . ')',
            ], 502);
        }

        AuditLogger::log($request, 'media.uploaded', 'minio', null, "Uploaded {$result['key']} to MinIO");

        return response()->json([
            'status' => 'success',
            'message' => 'Image uploaded to MinIO.',
            'data' => $result,
        ], 201);
    }

    public function deleteImage(Request $request)
    {
        $validated = $request->validate([
            'url' => 'nullable|string|max:500',
            'key' => 'nullable|string|max:500',
        ]);

        $target = $validated['url'] ?? $validated['key'] ?? null;
        if (!$target) {
            return response()->json([
                'status' => 'error',
                'message' => 'Provide either url or key.',
            ], 422);
        }

        $deleted = MinioMediaService::deleteByUrlOrKey($target);

        return response()->json([
            'status' => 'success',
            'message' => $deleted ? 'Image deleted from MinIO.' : 'Image not found or skipped.',
            'data' => ['deleted' => $deleted],
        ]);
    }
}
