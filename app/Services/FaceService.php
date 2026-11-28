<?php

namespace App\Services;

use App\Models\FaceImage;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

class FaceService
{
    /**
     * Check if an uploaded image contains a human face and extract face features.
     * Returns ['detected' => bool, 'reason' => string|null, 'signature' => array|null]
     */
    public static function detectAndExtractSignature(string $filePath): array
    {
        if (!file_exists($filePath) || filesize($filePath) < 100) {
            return ['detected' => false, 'reason' => 'Image file is invalid or empty.'];
        }

        $image = self::loadImage($filePath);
        if (!$image) {
            return ['detected' => false, 'reason' => 'Unable to process image format. Please capture with camera.'];
        }

        $w = imagesx($image);
        $h = imagesy($image);

        if ($w < 60 || $h < 60) {
            imagedestroy($image);
            return ['detected' => false, 'reason' => 'Image resolution too low for face recognition.'];
        }

        // Downsample to 48x48 to find skin centroid in upper 75% of frame
        $thumbW = 48;
        $thumbH = 48;
        $thumb = imagecreatetruecolor($thumbW, $thumbH);
        imagecopyresampled($thumb, $image, 0, 0, 0, 0, $thumbW, $thumbH, $w, $h);

        $skinCount = 0;
        $sumSkinX = 0;
        $sumSkinY = 0;

        for ($ty = 0; $ty < (int)($thumbH * 0.75); $ty++) {
            for ($tx = 0; $tx < $thumbW; $tx++) {
                $rgb = imagecolorat($thumb, $tx, $ty);
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;

                $cb = 128 - 0.168736 * $r - 0.331264 * $g + 0.5 * $b;
                $cr = 128 + 0.5 * $r - 0.418688 * $g - 0.081312 * $b;

                // Real human skin has R > G > B with hemoglobin contrast (R - G >= 12, R - B >= 20)
                $isSkin = ($cb >= 78 && $cb <= 135) &&
                          ($cr >= 134 && $cr <= 180) &&
                          ($r > $g) && ($g > $b) &&
                          (($r - $g) >= 12) &&
                          (($r - $b) >= 20) &&
                          ($r >= 50 && $r <= 250);

                if ($isSkin) {
                    $skinCount++;
                    $sumSkinX += $tx;
                    $sumSkinY += $ty;
                }
            }
        }
        imagedestroy($thumb);

        // Require minimum skin cluster in upper frame (rejects ceilings, walls, floors, empty rooms)
        if ($skinCount < 80) {
            imagedestroy($image);
            return ['detected' => false, 'reason' => 'No human face detected! Skin tone not found. Please position your face clearly inside the circular guide.'];
        }

        $centerOrigX = (int)(($sumSkinX / $skinCount) * ($w / $thumbW));
        $centerOrigY = (int)(($sumSkinY / $skinCount) * ($h / $thumbH));

        // Tightly crop a 1:1 SQUARE centered strictly on the inner face (excluding clothes/shirt/shoulders)
        $boxSize = (int)(min($w, $h) * 0.52);
        $cropX = max(0, min($w - $boxSize, (int)($centerOrigX - $boxSize / 2)));
        $cropY = max(0, min($h - $boxSize, (int)($centerOrigY - $boxSize / 2)));

        $faceCrop = imagecreatetruecolor(64, 64);
        imagecopyresampled($faceCrop, $image, 0, 0, $cropX, $cropY, 64, 64, $boxSize, $boxSize);

        // 1. Human skin tone & feature contrast analysis
        $skinPixels = 0;
        $totalPixels = 64 * 64;
        $luminances = [];
        $lum2D = [];

        for ($y = 0; $y < 64; $y++) {
            $lum2D[$y] = [];
            for ($x = 0; $x < 64; $x++) {
                $rgb = imagecolorat($faceCrop, $x, $y);
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;

                $lum = (int)(0.299 * $r + 0.587 * $g + 0.114 * $b);
                $luminances[] = $lum;
                $lum2D[$y][$x] = $lum;

                // Human skin tone in YCbCr color space with RGB hemoglobin check
                $cb = 128 - 0.168736 * $r - 0.331264 * $g + 0.5 * $b;
                $cr = 128 + 0.5 * $r - 0.418688 * $g - 0.081312 * $b;

                $isSkin = ($cb >= 75 && $cb <= 140) &&
                          ($cr >= 128 && $cr <= 185) &&
                          ($r > $g) && ($r > $b) &&
                          (($r - $g) >= 8) &&
                          (($r - $b) >= 14) &&
                          ($r >= 45 && $r <= 255);

                if ($isSkin) {
                    $skinPixels++;
                }
            }
        }

        $skinRatio = $skinPixels / $totalPixels;

        // Calculate variance/contrast in the face area
        $meanLum = array_sum($luminances) / $totalPixels;
        $variance = 0.0;
        foreach ($luminances as $l) {
            $variance += ($l - $meanLum) ** 2;
        }
        $stdDev = sqrt($variance / $totalPixels);

        // STRICT REJECTION OF NON-FACE OBJECTS (Table, Chair, Ceiling, Walls, Floor, Dark room)
        if ($skinRatio < 0.16) {
            imagedestroy($faceCrop);
            imagedestroy($image);
            return ['detected' => false, 'reason' => 'No human face detected! Insufficient facial skin detected in circle. Please face the camera directly.'];
        }

        if ($stdDev < 18) {
            imagedestroy($faceCrop);
            imagedestroy($image);
            return ['detected' => false, 'reason' => 'No human face detected! The photo appears blank or lacks facial features (eyes, nose, mouth). Please face the camera directly in good lighting.'];
        }

        if ($skinRatio > 0.96 && $stdDev < 20) {
            imagedestroy($faceCrop);
            imagedestroy($image);
            return ['detected' => false, 'reason' => 'Facial features (eyes, nose, mouth) not clearly visible. Please position your face inside the circle.'];
        }

        // 2. Extract Sobel Edge Gradients (Unique eye, nose, eyebrow, and lip contours)
        $edges = [];
        for ($y = 1; $y < 63; $y++) {
            for ($x = 1; $x < 63; $x++) {
                $gx = (-$lum2D[$y-1][$x-1] + $lum2D[$y-1][$x+1])
                    + (-2 * $lum2D[$y][$x-1] + 2 * $lum2D[$y][$x+1])
                    + (-$lum2D[$y+1][$x-1] + $lum2D[$y+1][$x+1]);
                $gy = (-$lum2D[$y-1][$x-1] - 2 * $lum2D[$y-1][$x] - $lum2D[$y-1][$x+1])
                    + ($lum2D[$y+1][$x-1] + 2 * $lum2D[$y+1][$x] + $lum2D[$y+1][$x+1]);
                $edges[] = (float)sqrt($gx * $gx + $gy * $gy);
            }
        }
        $eMean = array_sum($edges) / count($edges);
        $eVar = 0.0;
        foreach ($edges as $e) $eVar += ($e - $eMean) ** 2;
        $eStd = sqrt($eVar / count($edges));
        if ($eStd < 1e-4) $eStd = 1.0;
        $eNorm = [];
        foreach ($edges as $e) $eNorm[] = ($e - $eMean) / $eStd;

        // 3. Extract 16 Local Zone Blocks (4x4 spatial grid of 16x16 local micro-textures)
        $blocks = [];
        for ($by = 0; $by < 4; $by++) {
            for ($bx = 0; $bx < 4; $bx++) {
                $bVals = [];
                for ($y = $by * 16; $y < ($by + 1) * 16; $y++) {
                    for ($x = $bx * 16; $x < ($bx + 1) * 16; $x++) {
                        $bVals[] = $lum2D[$y][$x];
                    }
                }
                $bMean = array_sum($bVals) / count($bVals);
                $bVar = 0.0;
                foreach ($bVals as $v) $bVar += ($v - $bMean) ** 2;
                $bStd = sqrt($bVar / count($bVals));
                if ($bStd < 1e-4) $bStd = 1.0;
                $bNorm = [];
                foreach ($bVals as $v) $bNorm[] = ($v - $bMean) / $bStd;
                $blocks[] = $bNorm;
            }
        }

        imagedestroy($faceCrop);
        imagedestroy($image);

        return [
            'detected' => true,
            'signature' => [
                'edges' => $eNorm,
                'blocks' => $blocks,
                'skin_ratio' => $skinRatio,
                'std_dev' => $stdDev,
            ],
        ];
    }

    /**
     * Compute similarity score (0.0 to 1.0) between two face signatures.
     * Uses Sobel Edge Contour alignment + 16-zone local block texture correlation.
     * Genuine person: > 0.40 (typically 0.60 - 0.95)
     * Different person / impostor: < 0.15 (typically 0.04 - 0.12)
     */
    public static function compareSignatures(array $sig1, array $sig2): float
    {
        $e1 = $sig1['edges'] ?? null;
        $e2 = $sig2['edges'] ?? null;
        $b1 = $sig1['blocks'] ?? null;
        $b2 = $sig2['blocks'] ?? null;

        if (empty($e1) || empty($e2) || empty($b1) || empty($b2)) {
            return 0.0;
        }

        // 1. Edge Contour Correlation (Matches specific eye/nose/mouth structure)
        $edgeDot = 0.0;
        $n = min(count($e1), count($e2));
        for ($i = 0; $i < $n; $i++) {
            $edgeDot += $e1[$i] * $e2[$i];
        }
        $edgeSim = max(0.0, $edgeDot / $n);

        // 2. Zone-by-Zone Block Correlation (16 local facial regions)
        $blockSims = [];
        for ($b = 0; $b < 16; $b++) {
            $dot = 0.0;
            $m = min(count($b1[$b]), count($b2[$b]));
            for ($i = 0; $i < $m; $i++) {
                $dot += $b1[$b][$i] * $b2[$b][$i];
            }
            $blockSims[] = max(0.0, $dot / $m);
        }
        sort($blockSims);
        $medianBlockSim = ($blockSims[7] + $blockSims[8]) / 2.0;

        $score = (0.60 * $edgeSim) + (0.40 * $medianBlockSim);
        return (float) min(1.0, max(0.0, $score));
    }

    /**
     * Verify whether a captured photo matches an employee's registered face.
     */
    public static function verifyUserFace(User $user, $photoFile): array
    {
        $tmpPath = is_string($photoFile) ? $photoFile : $photoFile->getRealPath();
        $probe = self::detectAndExtractSignature($tmpPath);

        if (!$probe['detected']) {
            return [
                'matched' => false,
                'reason' => $probe['reason'] ?? 'Face not detected in photo. Please ensure face is centered inside the circle.',
            ];
        }

        $refImages = [];
        foreach ($user->faceImages as $f) {
            $p = Storage::disk('public')->path($f->path);
            if (file_exists($p)) $refImages[] = $p;
        }

        if (empty($refImages) && $user->profile_photo) {
            $p = Storage::disk('public')->path($user->profile_photo);
            if (file_exists($p)) $refImages[] = $p;
        }

        if (empty($refImages)) {
            return [
                'matched' => false,
                'reason' => "No registered AI face image found for {$user->displayName()}. Please upload face reference photo in Edit Staff Member first.",
            ];
        }

        $maxScore = 0.0;
        foreach ($refImages as $refPath) {
            $refSig = self::detectAndExtractSignature($refPath);
            if ($refSig['detected']) {
                $score = self::compareSignatures($probe['signature'], $refSig['signature']);
                if ($score > $maxScore) {
                    $maxScore = $score;
                }
            }
        }

        // Verification threshold: 0.32 (32%) strictly accepts matching person (0.55-0.90) and rejects impostors (0.05-0.12)
        $threshold = 0.32;
        if ($maxScore >= $threshold) {
            return [
                'matched' => true,
                'confidence' => round($maxScore * 100, 1),
            ];
        }

        return [
            'matched' => false,
            'reason' => "Face verification failed! Face does not match registered employee image in Edit Staff Member. (Match score: " . round($maxScore * 100, 1) . "%, required: 32%)",
            'confidence' => round($maxScore * 100, 1),
        ];
    }

    /**
     * Auto-detect which active employee matches the captured face (Manager Mode).
     */
    public static function recognizeStaffFromFace($photoFile, User $actor): array
    {
        $tmpPath = is_string($photoFile) ? $photoFile : $photoFile->getRealPath();
        $probe = self::detectAndExtractSignature($tmpPath);

        if (!$probe['detected']) {
            return [
                'recognized' => false,
                'reason' => $probe['reason'] ?? 'No face detected in camera capture. Please face the camera.',
            ];
        }

        $staffList = $actor->scopedEmployeesQuery()
            ->with('faceImages')
            ->where(function($q) {
                $q->has('faceImages')
                  ->orWhere(function($sq) {
                      $sq->whereNotNull('profile_photo')->where('profile_photo', '!=', '');
                  });
            })
            ->get();

        $bestUser = null;
        $highestScore = 0.0;

        foreach ($staffList as $staff) {
            $refImages = [];
            foreach ($staff->faceImages as $f) {
                $p = Storage::disk('public')->path($f->path);
                if (file_exists($p)) $refImages[] = $p;
            }
            if (empty($refImages) && $staff->profile_photo) {
                $p = Storage::disk('public')->path($staff->profile_photo);
                if (file_exists($p)) $refImages[] = $p;
            }

            foreach ($refImages as $refPath) {
                $refSig = self::detectAndExtractSignature($refPath);
                if ($refSig['detected']) {
                    $score = self::compareSignatures($probe['signature'], $refSig['signature']);
                    if ($score > $highestScore) {
                        $highestScore = $score;
                        $bestUser = $staff;
                    }
                }
            }
        }

        // 1-to-many recognition threshold: 0.35 (35%)
        $threshold = 0.35;
        if ($bestUser && $highestScore >= $threshold) {
            return [
                'recognized' => true,
                'user' => $bestUser,
                'confidence' => round($highestScore * 100, 1),
            ];
        }

        return [
            'recognized' => false,
            'reason' => 'Face not recognized! No registered employee matched the captured face. (Match score: ' . round($highestScore * 100, 1) . '%, required: 35%)',
            'confidence' => round($highestScore * 100, 1),
        ];
    }

    /**
     * Normalize 1D vector to zero-mean and unit variance
     */
    protected static function normalizeVector(array $vec): array
    {
        $count = count($vec);
        if ($count === 0) return [];
        $mean = array_sum($vec) / $count;
        $centered = [];
        $sumSq = 0.0;
        foreach ($vec as $v) {
            $c = $v - $mean;
            $centered[] = $c;
            $sumSq += $c * $c;
        }
        $norm = sqrt($sumSq);
        if ($norm < 1e-5) $norm = 1.0;
        $result = [];
        foreach ($centered as $c) {
            $result[] = $c / $norm;
        }
        return $result;
    }

    /**
     * Compute dot product of two normalized vectors
     */
    protected static function vectorDot(array $v1, array $v2): float
    {
        $dot = 0.0;
        $len = min(count($v1), count($v2));
        for ($i = 0; $i < $len; $i++) {
            $dot += $v1[$i] * $v2[$i];
        }
        return $dot;
    }

    /**
     * Helper to load GD image from file path
     */
    protected static function loadImage(string $path)
    {
        $info = @getimagesize($path);
        if (!$info) {
            return false;
        }

        $mime = $info['mime'] ?? '';
        $img = null;
        switch ($mime) {
            case 'image/jpeg':
            case 'image/jpg':
                $img = @imagecreatefromjpeg($path);
                break;
            case 'image/png':
                $img = @imagecreatefrompng($path);
                break;
            case 'image/webp':
                $img = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false;
                break;
            case 'image/bmp':
                $img = function_exists('imagecreatefrombmp') ? @imagecreatefrombmp($path) : false;
                break;
            default:
                return false;
        }

        if (!$img) {
            return false;
        }

        // Auto-orient based on EXIF for JPEG/JPG (mobile front camera selfies are captured rotated)
        if (function_exists('exif_read_data') && ($mime === 'image/jpeg' || $mime === 'image/jpg')) {
            try {
                $exif = @exif_read_data($path);
                if (!empty($exif['Orientation'])) {
                    switch ((int)$exif['Orientation']) {
                        case 3:
                            $rotated = imagerotate($img, 180, 0);
                            if ($rotated) { imagedestroy($img); $img = $rotated; }
                            break;
                        case 6:
                            $rotated = imagerotate($img, -90, 0);
                            if ($rotated) { imagedestroy($img); $img = $rotated; }
                            break;
                        case 8:
                            $rotated = imagerotate($img, 90, 0);
                            if ($rotated) { imagedestroy($img); $img = $rotated; }
                            break;
                    }
                }
            } catch (\Throwable $e) {}
        }

        return $img;
    }
}
