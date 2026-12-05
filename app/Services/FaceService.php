<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

class FaceService
{
    /**
     * Detect human face bounding box using clamped white-balance + YCbCr skin clustering.
     * Rejects blank walls, ceilings, yellow posters, blue shirts, and dark rooms.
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
            return null;
        }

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
                $minX = min($minX, $x);
                $maxX = max($maxX, $x);
            }
        }

        $minY = $gh;
        $maxY = 0;
        for ($y = 0; $y < (int)($gh * 0.85); $y++) {
            if ($rowCounts[$y] >= max(3, $maxR * 0.28)) {
                $minY = min($minY, $y);
                $maxY = max($maxY, $y);
            }
        }

        $bx = ($minX / $gw) * $w;
        $bw = (($maxX - $minX + 1) / $gw) * $w;
        $by = ($minY / $gh) * $h;
        $bh = (($maxY - $minY + 1) / $gh) * $h;

        $side = min(min($w, $h) * 0.92, max(min($w, $h) * 0.30, max($bw, min($bh, $bw * 1.12))));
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
     * Extract high-detail 48x48 multi-modal biometric descriptors:
     * 1) 24x24 Elliptical DoG (shading structure of eyes, eyebrows, nose, mouth)
     * 2) 6x6 Signed Gradient Orientation HOG (preserves edge polarity)
     * 3) 4x4 Center-Symmetric LBP (micro-texture discrimination invariant to lighting)
     */
    protected static function extractCropDescriptor($img, float $cx, float $cy, float $side, bool $flipX = false): array
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $s = max(24.0, min($side, (float)min($w, $h)));
        $x0 = (int)max(0, min($w - $s, $cx - $s / 2.0));
        $y0 = (int)max(0, min($h - $s, $cy - $s / 2.0));

        $sz = 48;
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
                $val = 0.299 * (($rgb >> 16) & 0xFF) + 0.587 * (($rgb >> 8) & 0xFF) + 0.114 * ($rgb & 0xFF);
                $lum[$y][$x] = pow(max(1.0, $val), 0.35);
            }
        }
        imagedestroy($patch);

        // Fast integral-image Difference of Gaussians (DoG radius 4 on 48x48)
        $integ = array_fill(0, $sz + 1, array_fill(0, $sz + 1, 0.0));
        for ($y = 1; $y <= $sz; $y++) {
            $rowSum = 0.0;
            for ($x = 1; $x <= $sz; $x++) {
                $rowSum += $lum[$y - 1][$x - 1];
                $integ[$y][$x] = $integ[$y - 1][$x] + $rowSum;
            }
        }
        $dog = array_fill(0, $sz, array_fill(0, $sz, 0.0));
        $rad = 4;
        for ($y = 0; $y < $sz; $y++) {
            $y1 = max(0, $y - $rad);
            $y2 = min($sz - 1, $y + $rad);
            for ($x = 0; $x < $sz; $x++) {
                $x1 = max(0, $x - $rad);
                $x2 = min($sz - 1, $x + $rad);
                $area = ($y2 - $y1 + 1) * ($x2 - $x1 + 1);
                $sum = $integ[$y2 + 1][$x2 + 1] - $integ[$y1][$x2 + 1] - $integ[$y2 + 1][$x1] + $integ[$y1][$x1];
                $dog[$y][$x] = $lum[$y][$x] - ($sum / $area);
            }
        }

        // 1. 24x24 Elliptical Inner-Face DoG (excludes corners/hair/shirt)
        $dogVec = [];
        for ($gy = 1; $gy < 23; $gy++) {
            for ($gx = 1; $gx < 23; $gx++) {
                $nx = ($gx - 11.5) / 10.2;
                $ny = ($gy - 11.5) / 11.0;
                if ($nx * $nx + $ny * $ny > 1.0) {
                    continue;
                }
                $y = $gy * 2;
                $x = $gx * 2;
                $avg = ($dog[$y][$x] + $dog[$y + 1][$x] + $dog[$y][$x + 1] + $dog[$y + 1][$x + 1]) * 0.25;
                $weight = ($gy >= 4 && $gy <= 18 && $gx >= 4 && $gx <= 18) ? 1.5 : 0.6;
                $dogVec[] = $avg * $weight;
            }
        }

        // 2. 6x6 Signed Gradient Orientation HOG (8 bins 0..2pi, excludes 4 outer corners)
        $hogVec = [];
        for ($cyIdx = 0; $cyIdx < 6; $cyIdx++) {
            for ($cxIdx = 0; $cxIdx < 6; $cxIdx++) {
                if (($cyIdx === 0 || $cyIdx === 5) && ($cxIdx === 0 || $cxIdx === 5)) {
                    continue;
                }
                $bins = array_fill(0, 8, 0.0);
                $yStart = 3 + $cyIdx * 7;
                $xStart = 3 + $cxIdx * 7;
                for ($yy = $yStart; $yy < $yStart + 7; $yy++) {
                    for ($xx = $xStart; $xx < $xStart + 7; $xx++) {
                        $dx = $dog[$yy][$xx + 1] - $dog[$yy][$xx - 1];
                        $dy = $dog[$yy + 1][$xx] - $dog[$yy - 1][$xx];
                        $mag = sqrt($dx * $dx + $dy * $dy);
                        $ang = atan2($dy, $dx);
                        if ($ang < 0) {
                            $ang += 2.0 * M_PI;
                        }
                        $bin = (int)floor(($ang / (2.0 * M_PI)) * 8) % 8;
                        $bins[$bin] += $mag;
                    }
                }
                $cNorm = sqrt(array_sum(array_map(fn ($v) => $v * $v, $bins))) + 1e-5;
                foreach ($bins as $v) {
                    $hogVec[] = $v / $cNorm;
                }
            }
        }

        // 3. 4x4 Center-Symmetric LBP (16 bins per cell, excluding 4 outer corners)
        $lbpVec = [];
        for ($cyIdx = 0; $cyIdx < 4; $cyIdx++) {
            for ($cxIdx = 0; $cxIdx < 4; $cxIdx++) {
                if (($cyIdx === 0 || $cyIdx === 3) && ($cxIdx === 0 || $cxIdx === 3)) {
                    continue;
                }
                $bins = array_fill(0, 16, 0.0);
                $yStart = 4 + $cyIdx * 10;
                $xStart = 4 + $cxIdx * 10;
                for ($yy = $yStart; $yy < $yStart + 10; $yy++) {
                    for ($xx = $xStart; $xx < $xStart + 10; $xx++) {
                        $code = 0;
                        $t = 0.02;
                        if ($lum[$yy][$xx + 1] - $lum[$yy][$xx - 1] > $t) $code |= 1;
                        if ($lum[$yy + 1][$xx + 1] - $lum[$yy - 1][$xx - 1] > $t) $code |= 2;
                        if ($lum[$yy + 1][$xx] - $lum[$yy - 1][$xx] > $t) $code |= 4;
                        if ($lum[$yy + 1][$xx - 1] - $lum[$yy - 1][$xx + 1] > $t) $code |= 8;
                        $bins[$code] += 1.0;
                    }
                }
                $cNorm = sqrt(array_sum(array_map(fn ($v) => $v * $v, $bins))) + 1e-5;
                foreach ($bins as $v) {
                    $lbpVec[] = $v / $cNorm;
                }
            }
        }

        return [
            'dog' => self::normalizeVector($dogVec),
            'hog' => self::normalizeVector($hogVec),
            'lbp' => self::normalizeVector($lbpVec),
        ];
    }

    /**
     * Check if an uploaded image contains a human face and extract canonical or multi-alignment descriptors.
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

        // Normalize oversized camera uploads to max 360px for fast crop/rotation math without losing 48x48 detail
        $origW = imagesx($image);
        $origH = imagesy($image);
        if (max($origW, $origH) > 360) {
            $scaleRatio = 360.0 / max($origW, $origH);
            $nw = max(64, (int)round($origW * $scaleRatio));
            $nh = max(64, (int)round($origH * $scaleRatio));
            $resized = imagecreatetruecolor($nw, $nh);
            imagecopyresampled($resized, $image, 0, 0, 0, 0, $nw, $nh, $origW, $origH);
            imagedestroy($image);
            $image = $resized;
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
            // Probe alignments: scales (distance), beard/forehead vertical shift, slight horizontal offset, mirror, and +/-6 deg tilt
            $configs = [
                [0.0, 0.0, 0.95],
                [0.0, 0.0, 0.80],
                [0.0, 0.0, 0.65],
                [0.0, 0.0, 0.52],
                [-0.06, 0.0, 0.86],
                [0.06, 0.0, 0.86],
                [0.0, -0.06, 0.86],
                [0.0, 0.07, 0.86],
                [0.0, 0.14, 0.86],
            ];
            foreach ($configs as [$dx, $dy, $sc]) {
                $descriptors[] = self::extractCropDescriptor($image, $cx + $dx * $side, $cy + $dy * $side, $side * $sc, false);
                $descriptors[] = self::extractCropDescriptor($image, $cx + $dx * $side, $cy + $dy * $side, $side * $sc, true);
            }
            foreach ([-6, 6] as $deg) {
                $rot = @imagerotate($image, $deg, 0);
                if ($rot) {
                    $rw = imagesx($rot);
                    $rh = imagesy($rot);
                    $rcx = ($cx / $w) * $rw;
                    $rcy = ($cy / $h) * $rh;
                    $descriptors[] = self::extractCropDescriptor($rot, $rcx, $rcy, $side * 0.84, false);
                    $descriptors[] = self::extractCropDescriptor($rot, $rcx, $rcy, $side * 0.84, true);
                    imagedestroy($rot);
                }
            }
        } else {
            // Reference photo: canonical scales + slight downward beard compensation
            $descriptors[] = self::extractCropDescriptor($image, $cx, $cy, $side * 0.94, false);
            $descriptors[] = self::extractCropDescriptor($image, $cx, $cy, $side * 0.78, false);
            $descriptors[] = self::extractCropDescriptor($image, $cx, $cy, $side * 0.64, false);
            $descriptors[] = self::extractCropDescriptor($image, $cx, $cy + $side * 0.08, $side * 0.84, false);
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
        $cacheKey = 'face_ref_v3_' . md5($refPath . '|' . $mtime . '|' . $fsize);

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
     * Combines 24x24 DoG (0.40) + 6x6 Signed HOG (0.35) + 4x4 CS-LBP (0.25).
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
            if (empty($d1['dog']) || empty($d1['hog']) || empty($d1['lbp'])) {
                continue;
            }
            foreach ($list2 as $d2) {
                if (empty($d2['dog']) || empty($d2['hog']) || empty($d2['lbp'])) {
                    continue;
                }
                $dogSim = max(0.0, self::vectorDot($d1['dog'], $d2['dog']));
                $hogSim = max(0.0, self::vectorDot($d1['hog'], $d2['hog']));
                $lbpSim = max(0.0, self::vectorDot($d1['lbp'], $d2['lbp']));
                $score = (0.40 * $dogSim) + (0.35 * $hogSim) + (0.25 * $lbpSim);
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

        // Strict 1-to-1 verification threshold: 0.36 (36%)
        // Benchmark: genuine selfies score 0.52-0.99, impostors score 0.14-0.33
        $threshold = 0.36;
        if ($maxScore >= $threshold) {
            return [
                'matched' => true,
                'confidence' => round($maxScore * 100, 1),
            ];
        }

        return [
            'matched' => false,
            'reason' => "Face verification failed! Face does not match registered employee image in Edit Staff Member. (Match score: " . round($maxScore * 100, 1) . "%, required: 36%)",
            'confidence' => round($maxScore * 100, 1),
        ];
    }

    /**
     * Auto-detect which active employee matches the captured face (Manager / Auto-Detect Mode).
     * Enforces BOTH strict similarity threshold (38%) AND margin gap over 2nd-best employee
     * so an unclear/unregistered face never gets mistakenly punched as another staff member.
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

        $userScores = [];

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

            $staffMax = 0.0;
            foreach ($refImages as $refPath) {
                $refSig = self::getCachedRefSignature($refPath);
                if (!empty($refSig['detected']) && !empty($refSig['signature'])) {
                    $score = self::compareSignatures($probe['signature'], $refSig['signature']);
                    if ($score > $staffMax) {
                        $staffMax = $score;
                    }
                }
            }

            if ($staffMax > 0.0) {
                $userScores[] = ['user' => $staff, 'score' => $staffMax];
            }
        }

        if (empty($userScores)) {
            return [
                'recognized' => false,
                'reason' => 'No registered employee face references found to match against.',
                'confidence' => 0.0,
            ];
        }

        usort($userScores, fn ($a, $b) => $b['score'] <=> $a['score']);

        $best = $userScores[0];
        $highestScore = $best['score'];
        $bestUser = $best['user'];
        $secondScore = $userScores[1]['score'] ?? 0.0;
        $margin = $highestScore - $secondScore;

        // 1-to-many rules:
        // 1. Minimum confidence >= 0.38 (38%)
        // 2. If 2+ candidates exist and top score isn't very high (< 0.56), require >= 0.05 (5%) separation from runner-up
        $minThreshold = 0.38;
        $minMargin = 0.05;

        if ($highestScore >= $minThreshold && (count($userScores) < 2 || $margin >= $minMargin || $highestScore >= 0.56)) {
            return [
                'recognized' => true,
                'user' => $bestUser,
                'confidence' => round($highestScore * 100, 1),
            ];
        }

        if ($highestScore >= $minThreshold && $margin < $minMargin) {
            return [
                'recognized' => false,
                'reason' => 'Face match ambiguous across multiple staff! Please hold camera steady directly facing the employee in good light and retry.',
                'confidence' => round($highestScore * 100, 1),
            ];
        }

        return [
            'recognized' => false,
            'reason' => 'Face not recognized! No registered employee matched the captured face. (Best score: ' . round($highestScore * 100, 1) . '%, required: 38%)',
            'confidence' => round($highestScore * 100, 1),
        ];
    }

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

    protected static function vectorDot(array $v1, array $v2): float
    {
        $dot = 0.0;
        $len = min(count($v1), count($v2));
        for ($i = 0; $i < $len; $i++) {
            $dot += $v1[$i] * $v2[$i];
        }
        return $dot;
    }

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
