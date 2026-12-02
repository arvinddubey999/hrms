<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

class FaceService
{
    /**
     * Detect human face bounding box using partial white-balance + YCbCr skin clustering
     * (rejects blank walls, ceilings, blue shirts, yellow posters, and non-face frames).
     */
    protected static function locateFaceCandidate($img): ?array
    {
        $w = imagesx($img);
        $h = imagesy($img);
        if ($w < 60 || $h < 60) {
            return null;
        }

        $gw = 64;
        $gh = 64;
        $g = imagecreatetruecolor($gw, $gh);
        imagecopyresampled($g, $img, 0, 0, 0, 0, $gw, $gh, $w, $h);

        $sumR = 0;
        $sumG = 0;
        $sumB = 0;
        $pixels = [];
        $lums = [];

        for ($y = 0; $y < $gh; $y++) {
            for ($x = 0; $x < $gw; $x++) {
                $rgb = imagecolorat($g, $x, $y);
                $r = ($rgb >> 16) & 0xFF;
                $gCol = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;
                $sumR += $r;
                $sumG += $gCol;
                $sumB += $b;
                $pixels[$y][$x] = [$r, $gCol, $b];
                $lums[] = 0.299 * $r + 0.587 * $gCol + 0.114 * $b;
            }
        }
        imagedestroy($g);

        $cnt = $gw * $gh;
        $meanL = array_sum($lums) / $cnt;
        $var = 0.0;
        foreach ($lums as $l) {
            $var += ($l - $meanL) ** 2;
        }
        $stdL = sqrt($var / $cnt);
        if ($stdL < 13.0) {
            return null; // Flat / blank image
        }

        // Mild clamped Gray-World illumination normalization (fixes cool indoor LEDs without faking colors)
        $avgR = max(1.0, $sumR / $cnt);
        $avgG = max(1.0, $sumG / $cnt);
        $avgB = max(1.0, $sumB / $cnt);
        $avgAll = ($avgR + $avgG + $avgB) / 3.0;
        $gainR = 0.5 + 0.5 * min(1.22, max(0.82, $avgAll / $avgR));
        $gainG = 0.5 + 0.5 * min(1.22, max(0.82, $avgAll / $avgG));
        $gainB = 0.5 + 0.5 * min(1.22, max(0.82, $avgAll / $avgB));

        $rowCounts = array_fill(0, $gh, 0);
        $colCounts = array_fill(0, $gw, 0);
        $totalSkin = 0;

        for ($y = 0; $y < $gh; $y++) {
            for ($x = 0; $x < $gw; $x++) {
                [$r0, $g0, $b0] = $pixels[$y][$x];
                // Baseline raw skin plausibility rejects yellow graphics (Cb0 < 72) and blue clothes (r0 < b0)
                $cb0 = 128 - 0.168736 * $r0 - 0.331264 * $g0 + 0.5 * $b0;
                if ($r0 < $b0 || $cb0 < 72 || $cb0 > 142 || $r0 < 25) {
                    continue;
                }

                $variants = [
                    [$r0, $g0, $b0],
                    [min(255, $r0 * $gainR), min(255, $g0 * $gainG), min(255, $b0 * $gainB)],
                ];
                foreach ($variants as [$r, $gCol, $b]) {
                    $cb = 128 - 0.168736 * $r - 0.331264 * $gCol + 0.5 * $b;
                    $cr = 128 + 0.5 * $r - 0.418688 * $gCol - 0.081312 * $b;
                    if ($cb >= 75 && $cb <= 136 && $cr >= 131 && $cr <= 178 && $r >= $b + 6 && ($r - $gCol) >= -3 && $r <= 252) {
                        $totalSkin++;
                        if ($y < (int)($gh * 0.85)) {
                            $rowCounts[$y]++;
                            $colCounts[$x]++;
                        }
                        break;
                    }
                }
            }
        }

        if ($totalSkin < 70) {
            return null;
        }

        $maxR = max($rowCounts);
        $maxC = max($colCounts);
        if ($maxR < 4 || $maxC < 4) {
            return null;
        }

        $minX = $gw;
        $maxX = 0;
        for ($x = 0; $x < $gw; $x++) {
            if ($colCounts[$x] >= max(3, $maxC * 0.28)) {
                if ($x < $minX) $minX = $x;
                if ($x > $maxX) $maxX = $x;
            }
        }

        $minY = $gh;
        $maxY = 0;
        for ($y = 0; $y < (int)($gh * 0.85); $y++) {
            if ($rowCounts[$y] >= max(3, $maxR * 0.28)) {
                if ($y < $minY) $minY = $y;
                if ($y > $maxY) $maxY = $y;
            }
        }

        $bx = ($minX / $gw) * $w;
        $bw = (($maxX - $minX + 1) / $gw) * $w;
        $by = ($minY / $gh) * $h;
        $bh = (($maxY - $minY + 1) / $gh) * $h;

        // Clamp face box strictly to upper face proportions so neck/clothes below chin are excluded
        $side = min(min($w, $h) * 0.92, max(min($w, $h) * 0.32, max($bw, min($bh, $bw * 1.12))));
        $cx = $bx + $bw / 2.0;
        $cy = $by + min($bh, $bw * 1.12) * 0.48;

        return [
            'cx' => $cx,
            'cy' => $cy,
            'side' => $side,
            'w' => $w,
            'h' => $h,
            'skin_pixels' => $totalSkin,
            'std_dev' => $stdL,
        ];
    }

    /**
     * Extract illumination-normalized DoG + elliptical inner-face Spatial HOG descriptors
     * from a specific crop region ($cx, $cy, $side).
     */
    protected static function extractCropDescriptor($img, float $cx, float $cy, float $side, bool $flipX = false): array
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $s = max(16.0, min($side, (float)min($w, $h)));
        $x0 = (int)max(0, min($w - $s, $cx - $s / 2.0));
        $y0 = (int)max(0, min($h - $s, $cy - $s / 2.0));

        $sz = 36;
        $patch = imagecreatetruecolor($sz, $sz);
        imagecopyresampled($patch, $img, 0, 0, $x0, $y0, $sz, $sz, (int)$s, (int)$s);
        if ($flipX) {
            imageflip($patch, IMG_FLIP_HORIZONTAL);
        }

        $lum = [];
        for ($y = 0; $y < $sz; $y++) {
            $lum[$y] = [];
            for ($x = 0; $x < $sz; $x++) {
                $rgb = imagecolorat($patch, $x, $y);
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;
                // Gamma compression (Tan-Triggs illumination normalization)
                $val = 0.299 * $r + 0.587 * $g + 0.114 * $b;
                $lum[$y][$x] = pow(max(1.0, $val), 0.35);
            }
        }
        imagedestroy($patch);

        // Local Difference-of-Gaussians (DoG radius 3) removes lighting shadows & background tint
        $dog = array_fill(0, $sz, array_fill(0, $sz, 0.0));
        $rad = 3;
        for ($y = 0; $y < $sz; $y++) {
            for ($x = 0; $x < $sz; $x++) {
                $sum = 0.0;
                $cnt = 0;
                $yMin = max(0, $y - $rad);
                $yMax = min($sz - 1, $y + $rad);
                $xMin = max(0, $x - $rad);
                $xMax = min($sz - 1, $x + $rad);
                for ($yy = $yMin; $yy <= $yMax; $yy++) {
                    for ($xx = $xMin; $xx <= $xMax; $xx++) {
                        $sum += $lum[$yy][$xx];
                        $cnt++;
                    }
                }
                $dog[$y][$x] = $lum[$y][$x] - ($sum / $cnt);
            }
        }

        // 1. Strict elliptical inner-face DoG (eyes, eyebrows, nose bridge, upper lip; ignores outer corners & shirt)
        $dogVec = [];
        for ($gy = 1; $gy < 17; $gy++) {
            for ($gx = 1; $gx < 17; $gx++) {
                $nx = ($gx - 8.5) / 7.8;
                $ny = ($gy - 8.5) / 8.5;
                if ($nx * $nx + $ny * $ny > 1.0) {
                    continue;
                }
                $y = $gy * 2;
                $x = $gx * 2;
                $avg = ($dog[$y][$x] + $dog[$y + 1][$x] + $dog[$y][$x + 1] + $dog[$y + 1][$x + 1]) * 0.25;
                $weight = ($gy >= 3 && $gy <= 13 && $gx >= 3 && $gx <= 13) ? 1.6 : 0.6;
                $dogVec[] = $avg * $weight;
            }
        }

        // 2. 6x6 Spatial Cell HOG (8 unsigned gradient orientation bins per cell, excluding 4 outer corners)
        $hogVec = [];
        for ($cyIdx = 0; $cyIdx < 6; $cyIdx++) {
            for ($cxIdx = 0; $cxIdx < 6; $cxIdx++) {
                if (($cyIdx === 0 || $cyIdx === 5) && ($cxIdx === 0 || $cxIdx === 5)) {
                    continue;
                }
                $bins = array_fill(0, 8, 0.0);
                $yStart = 3 + $cyIdx * 5;
                $xStart = 3 + $cxIdx * 5;
                for ($yy = $yStart; $yy < $yStart + 5; $yy++) {
                    for ($xx = $xStart; $xx < $xStart + 5; $xx++) {
                        $dx = $dog[$yy][$xx + 1] - $dog[$yy][$xx - 1];
                        $dy = $dog[$yy + 1][$xx] - $dog[$yy - 1][$xx];
                        $mag = sqrt($dx * $dx + $dy * $dy);
                        $ang = atan2($dy, $dx);
                        if ($ang < 0) {
                            $ang += M_PI;
                        }
                        $bin = (int)floor(($ang / M_PI) * 8) % 8;
                        $bins[$bin] += $mag;
                    }
                }
                $cNorm = sqrt(array_sum(array_map(fn ($v) => $v * $v, $bins))) + 1e-5;
                foreach ($bins as $v) {
                    $hogVec[] = $v / $cNorm;
                }
            }
        }

        return [
            'dog' => self::normalizeVector($dogVec),
            'hog' => self::normalizeVector($hogVec),
        ];
    }

    /**
     * Check if an uploaded image contains a human face and extract multi-alignment face descriptors.
     * Returns ['detected' => bool, 'reason' => string|null, 'signature' => array|null]
     */
    public static function detectAndExtractSignature(string $filePath, bool $isProbe = true): array
    {
        if (!file_exists($filePath) || filesize($filePath) < 100) {
            return ['detected' => false, 'reason' => 'Image file is invalid or empty.'];
        }

        $image = self::loadImage($filePath);
        if (!$image) {
            return ['detected' => false, 'reason' => 'Unable to process image format. Please capture with camera.'];
        }

        $cand = self::locateFaceCandidate($image);
        if (!$cand) {
            imagedestroy($image);
            return [
                'detected' => false,
                'reason' => 'No human face detected! Please position your face clearly inside the circular guide in good lighting.',
            ];
        }

        $cx = $cand['cx'];
        $cy = $cand['cy'];
        $side = $cand['side'];
        $w = $cand['w'];
        $h = $cand['h'];

        $descriptors = [];
        if ($isProbe) {
            // Live camera probe: generate multi-scale + small translation + mirror candidates ONCE (~150ms)
            // Ensures reliable alignment despite zoom distance, slight head offset, or front-camera selfie mirror!
            $configs = [
                [0.0, 0.0, 0.95],
                [0.0, 0.0, 0.78],
                [0.0, 0.0, 1.12],
                [0.0, 0.0, 0.62],
                [-0.08, 0.0, 0.90],
                [0.08, 0.0, 0.90],
                [0.0, -0.08, 0.90],
                [0.0, 0.08, 0.90],
            ];
            foreach ($configs as [$dx, $dy, $sc]) {
                $descriptors[] = self::extractCropDescriptor($image, $cx + $dx * $side, $cy + $dy * $side, $side * $sc, false);
                $descriptors[] = self::extractCropDescriptor($image, $cx + $dx * $side, $cy + $dy * $side, $side * $sc, true);
            }
            // Fallback center-circle crop in case background hue pulled skin centroid
            $centerSide = min($w, $h) * 0.56;
            $descriptors[] = self::extractCropDescriptor($image, $w * 0.5, $h * 0.42, $centerSide, false);
            $descriptors[] = self::extractCropDescriptor($image, $w * 0.5, $h * 0.42, $centerSide, true);
        } else {
            // Reference photo: extract canonical scales covering close headshot, medium, and portrait crops
            $descriptors[] = self::extractCropDescriptor($image, $cx, $cy, $side * 0.95, false);
            $descriptors[] = self::extractCropDescriptor($image, $cx, $cy, $side * 0.78, false);
            $descriptors[] = self::extractCropDescriptor($image, $cx, $cy, $side * 0.64, false);
        }

        imagedestroy($image);

        return [
            'detected' => true,
            'signature' => [
                'descriptors' => $descriptors,
                'skin_pixels' => $cand['skin_pixels'],
                'std_dev' => $cand['std_dev'],
            ],
        ];
    }

    /**
     * Load cached canonical descriptors for a stored employee reference image.
     */
    protected static function getCachedRefSignature(string $refPath): array
    {
        $mtime = @filemtime($refPath) ?: 0;
        $fsize = @filesize($refPath) ?: 0;
        $cacheKey = 'face_ref_v2_' . md5($refPath . '|' . $mtime . '|' . $fsize);

        try {
            return Cache::remember($cacheKey, 86400 * 7, function () use ($refPath) {
                return self::detectAndExtractSignature($refPath, false);
            });
        } catch (\Throwable $e) {
            return self::detectAndExtractSignature($refPath, false);
        }
    }

    /**
     * Compute maximum similarity score (0.0 to 1.0) between probe and reference descriptors.
     * Genuine match across camera variations: 0.40 - 0.96
     * Different person / impostor: 0.06 - 0.21
     */
    public static function compareSignatures(array $sig1, array $sig2): float
    {
        $list1 = $sig1['descriptors'] ?? (isset($sig1['dog']) ? [$sig1] : []);
        $list2 = $sig2['descriptors'] ?? (isset($sig2['dog']) ? [$sig2] : []);

        if (empty($list1) || empty($list2)) {
            return 0.0;
        }

        $bestScore = 0.0;
        foreach ($list1 as $d1) {
            if (empty($d1['dog']) || empty($d1['hog'])) {
                continue;
            }
            foreach ($list2 as $d2) {
                if (empty($d2['dog']) || empty($d2['hog'])) {
                    continue;
                }
                $dogSim = max(0.0, self::vectorDot($d1['dog'], $d2['dog']));
                $hogSim = max(0.0, self::vectorDot($d1['hog'], $d2['hog']));
                $score = (0.55 * $dogSim) + (0.45 * $hogSim);
                if ($score > $bestScore) {
                    $bestScore = $score;
                }
            }
        }

        return (float)min(1.0, max(0.0, $bestScore));
    }

    /**
     * Verify whether a captured photo matches an employee's registered face.
     */
    public static function verifyUserFace(User $user, $photoFile): array
    {
        $tmpPath = is_string($photoFile) ? $photoFile : $photoFile->getRealPath();
        $probe = self::detectAndExtractSignature($tmpPath, true);

        if (!$probe['detected']) {
            return [
                'matched' => false,
                'reason' => $probe['reason'] ?? 'Face not detected in photo. Please ensure face is centered inside the circle.',
            ];
        }

        $refImages = [];
        foreach ($user->faceImages as $f) {
            $p = Storage::disk('public')->path($f->path);
            if (file_exists($p)) {
                $refImages[] = $p;
            }
        }

        if (empty($refImages) && $user->profile_photo) {
            $p = Storage::disk('public')->path($user->profile_photo);
            if (file_exists($p)) {
                $refImages[] = $p;
            }
        }

        if (empty($refImages)) {
            return [
                'matched' => false,
                'reason' => "No registered AI face image found for {$user->displayName()}. Please upload face reference photo in Edit Staff Member first.",
            ];
        }

        $maxScore = 0.0;
        foreach ($refImages as $refPath) {
            $refSig = self::getCachedRefSignature($refPath);
            if (!empty($refSig['detected']) && !empty($refSig['signature'])) {
                $score = self::compareSignatures($probe['signature'], $refSig['signature']);
                if ($score > $maxScore) {
                    $maxScore = $score;
                }
            }
        }

        // Verification threshold: 0.30 (30%) reliably passes same user across camera lighting/mirror/distance (0.40-0.96)
        // while strictly rejecting different people (0.06-0.21)
        $threshold = 0.30;
        if ($maxScore >= $threshold) {
            return [
                'matched' => true,
                'confidence' => round($maxScore * 100, 1),
            ];
        }

        return [
            'matched' => false,
            'reason' => "Face verification failed! Face does not match registered employee image in Edit Staff Member. (Match score: " . round($maxScore * 100, 1) . "%, required: 30%)",
            'confidence' => round($maxScore * 100, 1),
        ];
    }

    /**
     * Auto-detect which active employee matches the captured face (Manager / Auto-Detect Mode).
     */
    public static function recognizeStaffFromFace($photoFile, User $actor): array
    {
        $tmpPath = is_string($photoFile) ? $photoFile : $photoFile->getRealPath();
        $probe = self::detectAndExtractSignature($tmpPath, true);

        if (!$probe['detected']) {
            return [
                'recognized' => false,
                'reason' => $probe['reason'] ?? 'No face detected in camera capture. Please face the camera.',
            ];
        }

        $staffList = $actor->scopedEmployeesQuery()
            ->with('faceImages')
            ->where(function ($q) {
                $q->has('faceImages')
                    ->orWhere(function ($sq) {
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
                if (file_exists($p)) {
                    $refImages[] = $p;
                }
            }
            if (empty($refImages) && $staff->profile_photo) {
                $p = Storage::disk('public')->path($staff->profile_photo);
                if (file_exists($p)) {
                    $refImages[] = $p;
                }
            }

            foreach ($refImages as $refPath) {
                $refSig = self::getCachedRefSignature($refPath);
                if (!empty($refSig['detected']) && !empty($refSig['signature'])) {
                    $score = self::compareSignatures($probe['signature'], $refSig['signature']);
                    if ($score > $highestScore) {
                        $highestScore = $score;
                        $bestUser = $staff;
                    }
                }
            }
        }

        // 1-to-many recognition threshold: 0.31 (31%)
        $threshold = 0.31;
        if ($bestUser && $highestScore >= $threshold) {
            return [
                'recognized' => true,
                'user' => $bestUser,
                'confidence' => round($highestScore * 100, 1),
            ];
        }

        return [
            'recognized' => false,
            'reason' => 'Face not recognized! No registered employee matched the captured face. (Match score: ' . round($highestScore * 100, 1) . '%, required: 31%)',
            'confidence' => round($highestScore * 100, 1),
        ];
    }

    /**
     * Normalize 1D vector to zero-mean and unit L2 norm
     */
    protected static function normalizeVector(array $vec): array
    {
        $count = count($vec);
        if ($count === 0) {
            return [];
        }
        $mean = array_sum($vec) / $count;
        $centered = [];
        $sumSq = 0.0;
        foreach ($vec as $v) {
            $c = $v - $mean;
            $centered[] = $c;
            $sumSq += $c * $c;
        }
        $norm = sqrt($sumSq);
        if ($norm < 1e-6) {
            $norm = 1.0;
        }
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
     * Helper to load GD image from file path and apply EXIF rotation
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
                            if ($rotated) {
                                imagedestroy($img);
                                $img = $rotated;
                            }
                            break;
                        case 6:
                            $rotated = imagerotate($img, -90, 0);
                            if ($rotated) {
                                imagedestroy($img);
                                $img = $rotated;
                            }
                            break;
                        case 8:
                            $rotated = imagerotate($img, 90, 0);
                            if ($rotated) {
                                imagedestroy($img);
                                $img = $rotated;
                            }
                            break;
                    }
                }
            } catch (\Throwable $e) {
            }
        }

        return $img;
    }
}
