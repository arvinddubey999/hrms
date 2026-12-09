<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FaceEmbedding;
use App\Models\FaceImage;
use App\Models\User;
use App\Services\FaceService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class FaceImageController extends Controller
{
    /**
     * Upload one or multiple face images (and optional on-device MobileFaceNet embeddings).
     * Supports multipart/form-data files and Base64 encoded strings.
     */
    public function upload(Request $request)
    {
        $user = $this->resolveUser($request);
        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'User not found or unauthenticated. Please pass Bearer token, user_id, or employee_code.',
            ], 401);
        }

        $authUser = $request->user();
        if ($authUser && (int) $authUser->id !== (int) $user->id) {
            $canManage = $authUser->isSuperAdmin()
                || $authUser->isAdmin()
                || $authUser->isManager()
                || $authUser->hasPermission('employee.edit')
                || $authUser->hasPermission('employees.edit')
                || $authUser->hasPermission('attendance.mark');
            if (!$canManage) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized to enroll face images for another employee.',
                ], 403);
            }
        }

        // If replace flag is true, remove existing face images and deactivate/delete linked embeddings first
        $replace = $request->boolean('replace') || $request->input('replace') === '1' || $request->input('replace') === 1;
        if ($replace) {
            foreach ($user->faceImages as $oldImg) {
                if (Schema::hasTable('face_embeddings')) {
                    FaceEmbedding::where('face_image_id', $oldImg->id)->delete();
                }
                if ($oldImg->path && Storage::disk('public')->exists($oldImg->path)) {
                    Storage::disk('public')->delete($oldImg->path);
                }
                $oldImg->delete();
            }
            if (Schema::hasTable('face_embeddings')) {
                FaceEmbedding::where('user_id', $user->id)->delete();
            }
        }

        $modelVersion = (string) ($request->input('model_version') ?: config('face.model_version', 'mobilefacenet_192_v1'));
        $source = (string) ($request->input('source') ?: 'mobile');

        // Optional array of 192-d embeddings matching each uploaded image index
        $rawEmbeddings = $request->input('embeddings');
        if (is_string($rawEmbeddings)) {
            $decodedEmb = json_decode($rawEmbeddings, true);
            $rawEmbeddings = is_array($decodedEmb) ? $decodedEmb : [];
        }
        $rawEmbeddings = is_array($rawEmbeddings) ? array_values($rawEmbeddings) : [];

        $rawQualities = $request->input('quality_scores');
        if (is_string($rawQualities)) {
            $decodedQ = json_decode($rawQualities, true);
            $rawQualities = is_array($decodedQ) ? $decodedQ : [];
        }
        $rawQualities = is_array($rawQualities) ? array_values($rawQualities) : [];

        $createdImages = [];
        $embeddingsStored = 0;
        $firstPath = null;
        $idx = 0;

        // 1. Process Multipart File Uploads
        $filesToProcess = [];
        $possibleKeys = ['face_images', 'images', 'photos', 'face_image', 'image', 'photo', 'file'];
        foreach ($possibleKeys as $key) {
            if ($request->hasFile($key)) {
                $files = $request->file($key);
                if (is_array($files)) {
                    foreach ($files as $f) {
                        if ($f && $f->isValid()) {
                            $filesToProcess[] = $f;
                        }
                    }
                } elseif ($files && $files->isValid()) {
                    $filesToProcess[] = $files;
                }
            }
        }

        foreach ($filesToProcess as $file) {
            $extension = strtolower($file->getClientOriginalExtension());
            if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp', 'bmp', 'heic'], true)) {
                continue;
            }

            $check = FaceService::validateUploadedImageFile($file->getRealPath());
            if (!$check['valid']) {
                return response()->json([
                    'success' => false,
                    'message' => 'Face upload rejected: ' . ($check['reason'] ?? 'Invalid image.'),
                ], 422);
            }

            // If client passed an embedding for this image, validate it strictly before storing
            $vecForFile = $rawEmbeddings[$idx] ?? null;
            if ($vecForFile !== null && FaceService::normalizeEmbedding($vecForFile) === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid face embedding vector submitted for image #' . ($idx + 1),
                ], 422);
            }

            $path = $file->store('faces', 'public');
            $record = $user->faceImages()->create([
                'path' => $path,
            ]);
            $createdImages[] = $record;
            if (!$firstPath) {
                $firstPath = $path;
            }

            if ($vecForFile !== null && Schema::hasTable('face_embeddings')) {
                $qScore = isset($rawQualities[$idx]) && is_numeric($rawQualities[$idx]) ? (float) $rawQualities[$idx] : null;
                $savedEmb = FaceService::storeEmbedding($user, is_string($vecForFile) ? json_decode($vecForFile, true) : $vecForFile, $modelVersion, $record->id, $source, $qScore);
                if ($savedEmb) {
                    $embeddingsStored++;
                }
            }

            $idx++;
        }

        // 2. Process Base64 Encoded Images
        $base64Inputs = [];
        $b64Keys = ['image_base64', 'face_base64', 'base64_image', 'photo_base64', 'face_image_base64'];
        foreach ($b64Keys as $bKey) {
            if ($request->filled($bKey)) {
                $val = $request->input($bKey);
                if (is_array($val)) {
                    $base64Inputs = array_merge($base64Inputs, $val);
                } elseif (is_string($val)) {
                    $base64Inputs[] = $val;
                }
            }
        }

        if ($request->has('base64_images') && is_array($request->input('base64_images'))) {
            $base64Inputs = array_merge($base64Inputs, $request->input('base64_images'));
        }

        foreach ($base64Inputs as $b64) {
            if (!is_string($b64) || empty(trim($b64))) {
                continue;
            }

            $ext = 'jpg';
            if (preg_match('/^data:image\/(\w+);base64,/', $b64, $matches)) {
                $ext = strtolower($matches[1]);
                if ($ext === 'jpeg') {
                    $ext = 'jpg';
                }
                $b64 = substr($b64, strpos($b64, ',') + 1);
            }

            $decoded = base64_decode($b64);
            if ($decoded !== false && strlen($decoded) > 0) {
                $tempPath = tempnam(sys_get_temp_dir(), 'face_');
                file_put_contents($tempPath, $decoded);
                $check = FaceService::validateUploadedImageFile($tempPath);
                @unlink($tempPath);

                if (!$check['valid']) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Face upload rejected: ' . ($check['reason'] ?? 'Invalid image.'),
                    ], 422);
                }

                $filename = 'faces/' . Str::random(40) . '.' . $ext;
                Storage::disk('public')->put($filename, $decoded);

                $record = $user->faceImages()->create([
                    'path' => $filename,
                ]);
                $createdImages[] = $record;
                if (!$firstPath) {
                    $firstPath = $filename;
                }

                $vecForFile = $rawEmbeddings[$idx] ?? null;
                if ($vecForFile !== null && Schema::hasTable('face_embeddings')) {
                    $qScore = isset($rawQualities[$idx]) && is_numeric($rawQualities[$idx]) ? (float) $rawQualities[$idx] : null;
                    $savedEmb = FaceService::storeEmbedding($user, is_string($vecForFile) ? json_decode($vecForFile, true) : $vecForFile, $modelVersion, $record->id, $source, $qScore);
                    if ($savedEmb) {
                        $embeddingsStored++;
                    }
                }
                $idx++;
            }
        }

        if (empty($createdImages)) {
            return response()->json([
                'success' => false,
                'message' => 'No valid face image files or base64 data found. Please send "face_images" (file/array) or "image_base64".',
            ], 422);
        }

        $setAsAvatar = $request->boolean('set_as_avatar') || $request->boolean('set_profile_photo');
        if ($setAsAvatar && $firstPath) {
            $user->update(['profile_photo' => $firstPath]);
        }

        $user->load('faceImages');

        return response()->json([
            'success' => true,
            'message' => count($createdImages) . ' face image(s) uploaded' . ($embeddingsStored > 0 ? " & {$embeddingsStored} AI vector(s) enrolled." : '.'),
            'user' => [
                'id' => $user->id,
                'employee_code' => $user->employee_code,
                'name' => $user->displayName(),
                'department' => $user->department ?? '',
                'designation' => $user->designation ?? '',
                'avatar_url' => $user->avatarUrl(),
            ],
            'uploaded_count' => count($createdImages),
            'embeddings_stored' => $embeddingsStored,
            'face_images' => $this->formatFaceImages($user),
        ], 201);
    }

    /**
     * Get list of face images and AI embedding status for an employee.
     */
    public function index(Request $request)
    {
        $user = $this->resolveUser($request);
        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'User not found or unauthenticated.',
            ], 401);
        }

        $activeVersion = (string) config('face.model_version', 'mobilefacenet_192_v1');
        $images = $this->formatFaceImages($user);
        $embeddingsCount = Schema::hasTable('face_embeddings')
            ? $user->faceEmbeddings()->where('is_active', true)->where('model_version', $activeVersion)->count()
            : 0;
        $pendingCount = collect($images)->where('has_embedding', false)->count();

        return response()->json([
            'success' => true,
            'user' => [
                'id' => $user->id,
                'employee_code' => $user->employee_code,
                'name' => $user->displayName(),
                'avatar_url' => $user->avatarUrl(),
            ],
            'model_version' => $activeVersion,
            'total' => count($images),
            'embeddings_count' => $embeddingsCount,
            'pending_sync_count' => $pendingCount,
            'face_images' => $images,
        ]);
    }

    /**
     * List ONLY pending face images (without current model_version embeddings)
     * for migration / Web-uploaded enrollment sync via the Flutter mobile app.
     */
    public function pendingEmbeddings(Request $request)
    {
        $actor = $request->user();
        if (!$actor) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated'], 401);
        }

        $activeVersion = (string) config('face.model_version', 'mobilefacenet_192_v1');
        $targetUserId = $request->query('user_id');

        if ($targetUserId && (int) $targetUserId !== (int) $actor->id) {
            $canManage = $actor->isSuperAdmin()
                || $actor->isAdmin()
                || $actor->isManager()
                || $actor->hasPermission('employee.edit')
                || $actor->hasPermission('employees.edit')
                || $actor->hasPermission('attendance.mark');
            if (!$canManage) {
                return response()->json(['success' => false, 'message' => 'Forbidden'], 403);
            }
            $users = User::where('id', (int) $targetUserId)->where('status', 'active')->with('faceImages')->get();
        } elseif ($targetUserId) {
            $users = User::where('id', $actor->id)->with('faceImages')->get();
        } else {
            $canManage = $actor->isSuperAdmin()
                || $actor->isAdmin()
                || $actor->isManager()
                || $actor->hasPermission('employee.edit')
                || $actor->hasPermission('employees.edit')
                || $actor->hasPermission('attendance.mark');
            $query = $canManage ? $actor->scopedEmployeesQuery() : User::where('id', $actor->id);
            $users = $query->has('faceImages')->with('faceImages')->get();
        }

        $pending = [];
        foreach ($users as $u) {
            foreach ($u->faceImages as $fImg) {
                $hasCurrent = Schema::hasTable('face_embeddings')
                    && FaceEmbedding::where('face_image_id', $fImg->id)
                        ->where('model_version', $activeVersion)
                        ->where('is_active', true)
                        ->exists();
                if (!$hasCurrent && $fImg->path) {
                    $pending[] = [
                        'face_image_id' => $fImg->id,
                        'user_id' => $u->id,
                        'user_name' => $u->displayName(),
                        'employee_code' => $u->employee_code,
                        'image_url' => $fImg->url,
                    ];
                }
            }
        }

        return response()->json([
            'success' => true,
            'model_version' => $activeVersion,
            'pending_count' => count($pending),
            'pending' => $pending,
        ]);
    }

    /**
     * Store a verified on-device MobileFaceNet embedding for self or managed staff
     * (used by direct camera enrollment AND migration of Web-uploaded photos).
     */
    public function storeEmbeddings(Request $request)
    {
        $actor = $request->user();
        if (!$actor) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated'], 401);
        }

        if (!Schema::hasTable('face_embeddings')) {
            return response()->json(['success' => false, 'message' => 'face_embeddings table missing. Run migrations.'], 500);
        }

        $data = $request->validate([
            'user_id' => 'nullable|exists:users,id',
            'model_version' => 'required|string|max:64',
            'source' => 'nullable|string|max:32',
            'replace' => 'nullable|boolean',
            'items' => 'nullable|array',
            'items.*.face_image_id' => 'nullable|exists:face_images,id',
            'items.*.embedding' => 'required|array',
            'items.*.quality_score' => 'nullable|numeric',
            'embedding' => 'nullable|array',
            'face_image_id' => 'nullable|exists:face_images,id',
            'quality_score' => 'nullable|numeric',
        ]);

        $targetId = (int) ($data['user_id'] ?? $actor->id);
        $target = User::findOrFail($targetId);

        if ($target->id !== $actor->id) {
            $canManage = $actor->isSuperAdmin()
                || $actor->isAdmin()
                || $actor->isManager()
                || $actor->hasPermission('employee.edit')
                || $actor->hasPermission('employees.edit')
                || $actor->hasPermission('attendance.mark');
            if (!$canManage) {
                return response()->json(['success' => false, 'message' => 'Unauthorized to store embeddings for another employee.'], 403);
            }
        }

        $expectedVersion = (string) config('face.model_version', 'mobilefacenet_192_v1');
        if ($data['model_version'] !== $expectedVersion) {
            return response()->json([
                'success' => false,
                'message' => "Model version mismatch ({$data['model_version']}). Expected {$expectedVersion}.",
            ], 422);
        }

        if (!empty($data['replace'])) {
            FaceEmbedding::where('user_id', $target->id)
                ->where('model_version', $expectedVersion)
                ->update(['is_active' => false]);
        }

        $items = $data['items'] ?? [];
        if (empty($items) && !empty($data['embedding'])) {
            $items[] = [
                'face_image_id' => $data['face_image_id'] ?? null,
                'embedding' => $data['embedding'],
                'quality_score' => $data['quality_score'] ?? null,
            ];
        }

        $stored = 0;
        $source = $data['source'] ?? 'mobile';
        foreach ($items as $item) {
            $faceImgId = isset($item['face_image_id']) ? (int) $item['face_image_id'] : null;
            if ($faceImgId) {
                $fImg = FaceImage::find($faceImgId);
                if (!$fImg || (int) $fImg->user_id !== (int) $target->id) {
                    continue;
                }
            }
            $saved = FaceService::storeEmbedding(
                $target,
                $item['embedding'],
                $expectedVersion,
                $faceImgId,
                $source,
                isset($item['quality_score']) ? (float) $item['quality_score'] : null
            );
            if ($saved) {
                $stored++;
            }
        }

        if ($stored === 0) {
            return response()->json([
                'success' => false,
                'message' => 'No valid 192-dimensional embeddings were provided.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => "{$stored} AI face embedding(s) enrolled for {$target->displayName()}.",
            'stored_count' => $stored,
            'active_embeddings_count' => $target->faceEmbeddings()->where('is_active', true)->where('model_version', $expectedVersion)->count(),
        ]);
    }

    /**
     * Delete a specific face image by ID (and remove linked embeddings).
     */
    public function destroy(Request $request, $id)
    {
        $user = $this->resolveUser($request);
        $image = FaceImage::find($id);

        if (!$image) {
            return response()->json([
                'success' => false,
                'message' => 'Face image not found.',
            ], 404);
        }

        if ($user && !$user->isAdmin() && !$user->isManager() && $image->user_id !== $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized to delete this face image.',
            ], 403);
        }

        if (Schema::hasTable('face_embeddings')) {
            FaceEmbedding::where('face_image_id', $image->id)->delete();
        }
        if ($image->path && Storage::disk('public')->exists($image->path)) {
            Storage::disk('public')->delete($image->path);
        }
        $image->delete();

        return response()->json([
            'success' => true,
            'message' => 'Face image deleted successfully.',
        ]);
    }

    /**
     * Delete multiple face images or single face image via POST.
     */
    public function deleteMultiple(Request $request)
    {
        $user = $this->resolveUser($request);
        $ids = $request->input('ids');
        if (!$ids && $request->filled('id')) {
            $ids = [$request->input('id')];
        }

        if (empty($ids) || !is_array($ids)) {
            return response()->json([
                'success' => false,
                'message' => 'Please provide an array of image "ids" or single "id" to delete.',
            ], 422);
        }

        $query = FaceImage::whereIn('id', $ids);
        if ($user && !$user->isAdmin() && !$user->isManager()) {
            $query->where('user_id', $user->id);
        }

        $images = $query->get();
        $deletedCount = 0;

        foreach ($images as $img) {
            if (Schema::hasTable('face_embeddings')) {
                FaceEmbedding::where('face_image_id', $img->id)->delete();
            }
            if ($img->path && Storage::disk('public')->exists($img->path)) {
                Storage::disk('public')->delete($img->path);
            }
            $img->delete();
            $deletedCount++;
        }

        return response()->json([
            'success' => true,
            'message' => "{$deletedCount} face image(s) deleted successfully.",
            'deleted_count' => $deletedCount,
        ]);
    }

    /**
     * Get summary of active staff face enrollment status (no unnecessary image downloads).
     */
    public function registeredStaff(Request $request)
    {
        $activeVersion = (string) config('face.model_version', 'mobilefacenet_192_v1');
        $query = User::where('status', 'active')
            ->where(function ($q) {
                $q->has('faceImages')->orHas('faceEmbeddings');
            })
            ->with(['department', 'company']);

        if ($request->filled('company_id')) {
            $query->where('company_id', $request->input('company_id'));
        }
        if ($request->filled('department_id')) {
            $query->where('department_id', $request->input('department_id'));
        }

        $staff = $query->get()->map(function (User $u) use ($activeVersion) {
            $embCount = Schema::hasTable('face_embeddings')
                ? $u->faceEmbeddings()->where('is_active', true)->where('model_version', $activeVersion)->count()
                : 0;

            return [
                'id' => $u->id,
                'employee_code' => $u->employee_code,
                'name' => $u->displayName(),
                'department' => $u->department?->name ?? (string) $u->department,
                'designation' => $u->designation ?? '',
                'company' => $u->company?->name ?? '',
                'avatar_url' => $u->avatarUrl(),
                'embeddings_count' => $embCount,
                'face_images_count' => $u->faceImages()->count(),
            ];
        });

        return response()->json([
            'success' => true,
            'model_version' => $activeVersion,
            'total_staff' => $staff->count(),
            'staff' => $staff,
        ]);
    }

    protected function formatFaceImages(User $user): array
    {
        $activeVersion = (string) config('face.model_version', 'mobilefacenet_192_v1');
        $embByImage = [];
        if (Schema::hasTable('face_embeddings')) {
            $embByImage = FaceEmbedding::where('user_id', $user->id)
                ->where('model_version', $activeVersion)
                ->where('is_active', true)
                ->whereNotNull('face_image_id')
                ->pluck('face_image_id')
                ->flip()
                ->all();
        }

        return $user->faceImages()->latest()->get()->map(function (FaceImage $f) use ($embByImage, $activeVersion) {
            return [
                'id' => $f->id,
                'user_id' => $f->user_id,
                'path' => $f->path,
                'url' => $f->url,
                'has_embedding' => isset($embByImage[$f->id]),
                'model_version' => isset($embByImage[$f->id]) ? $activeVersion : null,
                'created_at' => $f->created_at,
            ];
        })->values()->all();
    }

    protected function resolveUser(Request $request): ?User
    {
        $userId = $request->input('user_id') ?? $request->input('employee_id');
        if ($userId) {
            $user = User::find($userId);
            if ($user) {
                return $user;
            }
        }

        if ($request->filled('employee_code')) {
            $user = User::where('employee_code', $request->input('employee_code'))->first();
            if ($user) {
                return $user;
            }
        }

        $authUser = $request->user();
        if ($authUser) {
            return $authUser;
        }

        $token = $request->bearerToken() ?: $request->header('X-Api-Token');
        if ($token) {
            $user = User::where('api_token', $token)->first();
            if ($user) {
                return $user;
            }
        }

        if ($request->filled('phone')) {
            $user = User::where('phone', $request->input('phone'))->first();
            if ($user) {
                return $user;
            }
        }
        if ($request->filled('email')) {
            $user = User::where('email', $request->input('email'))->first();
            if ($user) {
                return $user;
            }
        }

        return null;
    }
}
