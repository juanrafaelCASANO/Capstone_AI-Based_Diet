<?php
session_start();
require_once '../config.php';

$nonce = $csp_nonce ?? (defined('CSP_NONCE') ? CSP_NONCE : base64_encode(random_bytes(16)));

if (!isset($_SESSION['user_id'])) {
    header("Location: ../auth/login.php");
    exit;
}

$user_id = $_SESSION['user_id'];

function dbTableExists($conn, $tableName) {
    try {
        $stmt = $conn->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = CURRENT_SCHEMA() AND table_name = ?");
        $stmt->execute([$tableName]);
        return (int)$stmt->fetchColumn() > 0;
    } catch (Exception $e) {
        return false;
    }
}

function dbTableColumns($conn, $tableName) {
    try {
        $stmt = $conn->prepare("SELECT column_name FROM information_schema.columns WHERE table_schema = CURRENT_SCHEMA() AND table_name = ?");
        $stmt->execute([$tableName]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (Exception $e) {
        return [];
    }
}

function pickFirstCol($columns, $candidates, $fallback = null) {
    foreach ($candidates as $col) {
        if (in_array($col, $columns, true)) {
            return $col;
        }
    }
    return $fallback;
}

function normalizeDashboardGoalCode($rawGoal) {
    $g = strtolower(trim((string)$rawGoal));
    if (strpos($g, 'lose') !== false || strpos($g, 'loss') !== false) {
        return 'lose';
    }
    if (strpos($g, 'gain') !== false || strpos($g, 'muscle') !== false) {
        return 'gain';
    }
    return 'maintain';
}

function formatDashboardGoalLabel($goalCode) {
    $code = normalizeDashboardGoalCode($goalCode);
    if ($code === 'lose') return 'Lose Weight';
    if ($code === 'gain') return 'Gain Weight';
    return 'Maintain Weight';
}

function computeBmiSummary($heightCm, $weightKg, int $age = 0) {
    $h = (float)$heightCm;
    $w = (float)$weightKg;
    if ($h <= 0 || $w <= 0) {
        return null;
    }
    $heightM = $h / 100.0;
    $bmi = round($w / ($heightM * $heightM), 1);
    $upperNormal = ($age >= 60) ? 27.0 : 25.0;

    if ($bmi < 18.5) {
        $category = 'Underweight';
        $goalCode = 'gain';
    } elseif ($bmi < $upperNormal) {
        $category = 'Normal';
        $goalCode = 'maintain';
    } elseif ($bmi < 30.0) {
        $category = 'Overweight';
        $goalCode = 'lose';
    } else {
        $category = 'Obese';
        $goalCode = 'lose';
    }

    return [
        'bmi' => number_format($bmi, 1, '.', ''),
        'category' => $category,
        'goal_code' => $goalCode,
        'goal_label' => formatDashboardGoalLabel($goalCode)
    ];
}

function evaluateMealAdherence($userRow) {
    $completed = max(0, (int)($userRow['completed_meals'] ?? 0));
    $total = 0;

    $rawProgress = trim((string)($userRow['meal_progress'] ?? ''));
    if ($rawProgress !== '') {
        $decoded = json_decode($rawProgress, true);
        if (is_array($decoded)) {
            if (!empty($decoded['total_meals']) && is_numeric($decoded['total_meals'])) {
                $total = max(0, (int)$decoded['total_meals']);
            } elseif (isset($decoded['meals']) && is_array($decoded['meals'])) {
                $total = count($decoded['meals']);
            } elseif (!empty($decoded['days']) && is_numeric($decoded['days'])) {
                $total = max(0, (int)$decoded['days']) * 3;
            }
        }
    }

    if ($total <= 0) {
        $rawPlan = trim((string)($userRow['meal_plan'] ?? ''));
        if ($rawPlan !== '') {
            $decodedPlan = json_decode($rawPlan, true);
            if (is_array($decodedPlan)) {
                if (!empty($decodedPlan['days']) && is_array($decodedPlan['days'])) {
                    foreach ($decodedPlan['days'] as $dayItem) {
                        if (is_array($dayItem) && !empty($dayItem['meals']) && is_array($dayItem['meals'])) {
                            $total += count($dayItem['meals']);
                        } else {
                            $total += 3;
                        }
                    }
                } elseif (!empty($decodedPlan['plan_days']) && is_numeric($decodedPlan['plan_days'])) {
                    $total = max(0, (int)$decodedPlan['plan_days']) * 3;
                }
            }
        }
    }

    if ($total <= 0 && $completed > 0) {
        $total = max($completed, 21);
    }

    $pct = $total > 0 ? round(min(100, ($completed / $total) * 100), 1) : 0.0;

    return [
        'completed_meals' => $completed,
        'total_meals' => $total,
        'adherence_pct' => $pct
    ];
}

function evaluateResultLegitimacy(
    ?float $previousWeight,
    ?string $previousDateRaw,
    float $currentWeight,
    ?string $currentDateRaw,
    float $adherencePct,
    bool $hasProofOrNote = false
): array {
    if ($previousWeight === null || $previousWeight <= 0) {
        return [
            'legitimacy_status' => 'Baseline Recorded',
            'badge_tone' => 'steady',
            'reason' => 'Initial weight baseline set; subsequent check-ins will be evaluated against this record.'
        ];
    }

    $deltaKg = round($currentWeight - $previousWeight, 1);
    $daysElapsed = 7.0;

    if ($previousDateRaw && $currentDateRaw) {
        $prevTs = strtotime($previousDateRaw);
        $currTs = strtotime($currentDateRaw);
        if ($prevTs !== false && $currTs !== false && $currTs > $prevTs) {
            $daysElapsed = max(1.0, ($currTs - $prevTs) / 86400.0);
        }
    }

    $maxRealisticDelta = round(max(1.0, ($daysElapsed / 7.0) * 1.5), 1);
    $absDelta = abs($deltaKg);

    if ($absDelta > $maxRealisticDelta) {
        return [
            'legitimacy_status' => 'Unusual Change Flagged',
            'badge_tone' => 'alert',
            'reason' => "Change of {$deltaKg} kg over " . round($daysElapsed, 1) . " day(s) exceeds the typical {$maxRealisticDelta} kg threshold; double-check entry or consult a nutritionist."
        ];
    }

    if ($adherencePct >= 60.0 && ($hasProofOrNote || $absDelta >= 0.2)) {
        return [
            'legitimacy_status' => 'Verified Consistent',
            'badge_tone' => 'good',
            'reason' => "Supported by {$adherencePct}% meal adherence and realistic weight movement (" . ($deltaKg > 0 ? '+' : '') . "{$deltaKg} kg)."
        ];
    }

    return [
        'legitimacy_status' => 'Logged (Needs More Adherence/Proof)',
        'badge_tone' => 'steady',
        'reason' => "Weight change (" . ($deltaKg > 0 ? '+' : '') . "{$deltaKg} kg) is within normal range; log meals consistently or add check-in notes for stronger proof."
    ];
}

function fetchProgressHistory($conn, $userId, $currentWeight, $currentHeight) {
    $entries = [];

    if (dbTableExists($conn, 'progress_logs')) {
        try {
            $cols = dbTableColumns($conn, 'progress_logs');
            $userCol = pickFirstCol($cols, ['user_id'], null);
            $weightCol = pickFirstCol($cols, ['weight_kg', 'weight'], null);
            $heightCol = pickFirstCol($cols, ['height_cm', 'height'], null);
            $bmiCol = pickFirstCol($cols, ['bmi'], null);
            $notesCol = pickFirstCol($cols, ['notes', 'note', 'remarks'], null);
            $dateCol = pickFirstCol($cols, ['logged_at', 'created_at', 'logged_date', 'id'], null);

            if ($userCol && $weightCol && $dateCol) {
                $sql = "SELECT * FROM \"progress_logs\" WHERE \"{$userCol}\" = ? ORDER BY \"{$dateCol}\" DESC, \"id\" DESC LIMIT 10";
                $stmt = $conn->prepare($sql);
                $stmt->execute([$userId]);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $r) {
                    $w = isset($r[$weightCol]) && is_numeric($r[$weightCol]) ? (float)$r[$weightCol] : null;
                    $h = ($heightCol && isset($r[$heightCol]) && is_numeric($r[$heightCol]) && (float)$r[$heightCol] > 0)
                        ? (float)$r[$heightCol]
                        : $currentHeight;
                    $bmiVal = ($bmiCol && isset($r[$bmiCol]) && is_numeric($r[$bmiCol]) && (float)$r[$bmiCol] > 0)
                        ? number_format((float)$r[$bmiCol], 1, '.', '')
                        : (($h && $w) ? computeBmiSummary($h, $w)['bmi'] : null);
                    $whenRaw = (string)($r[$dateCol] ?? '');
                    $whenLabel = $whenRaw !== '' ? date('M d, Y', strtotime($whenRaw)) : 'Recent';
                    $noteText = $notesCol ? trim((string)($r[$notesCol] ?? '')) : '';

                    if ($w !== null && $w > 0) {
                        $entries[] = [
                            'date_label' => $whenLabel,
                            'raw_date' => $whenRaw !== '' ? $whenRaw : null,
                            'weight' => round($w, 1),
                            'height' => $h ? round($h, 1) : null,
                            'bmi' => $bmiVal,
                            'notes' => $noteText,
                            'has_proof' => $noteText !== ''
                        ];
                    }
                }
            }
        } catch (Exception $e) {
            // Fall back to bmi_history or current snapshot
        }
    }

    if (empty($entries) && dbTableExists($conn, 'bmi_history')) {
        try {
            $cols = dbTableColumns($conn, 'bmi_history');
            $userCol = pickFirstCol($cols, ['user_id'], null);
            $weightCol = pickFirstCol($cols, ['weight_kg', 'weight'], null);
            $heightCol = pickFirstCol($cols, ['height_cm', 'height'], null);
            $bmiCol = pickFirstCol($cols, ['bmi'], null);
            $dateCol = pickFirstCol($cols, ['created_at', 'recorded_at', 'id'], null);

            if ($userCol && $dateCol) {
                $stmt = $conn->prepare("SELECT * FROM \"bmi_history\" WHERE \"{$userCol}\" = ? ORDER BY \"{$dateCol}\" DESC LIMIT 10");
                $stmt->execute([$userId]);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $r) {
                    $w = ($weightCol && isset($r[$weightCol]) && is_numeric($r[$weightCol]) && (float)$r[$weightCol] > 0)
                        ? (float)$r[$weightCol]
                        : $currentWeight;
                    $h = ($heightCol && isset($r[$heightCol]) && is_numeric($r[$heightCol]) && (float)$r[$heightCol] > 0)
                        ? (float)$r[$heightCol]
                        : $currentHeight;
                    $bmiVal = ($bmiCol && isset($r[$bmiCol]) && is_numeric($r[$bmiCol]) && (float)$r[$bmiCol] > 0)
                        ? number_format((float)$r[$bmiCol], 1, '.', '')
                        : (($h && $w) ? computeBmiSummary($h, $w)['bmi'] : null);
                    $whenRaw = (string)($r[$dateCol] ?? '');
                    $whenLabel = $whenRaw !== '' ? date('M d, Y', strtotime($whenRaw)) : 'Recent';

                    if ($w !== null && $w > 0) {
                        $entries[] = [
                            'date_label' => $whenLabel,
                            'raw_date' => $whenRaw !== '' ? $whenRaw : null,
                            'weight' => round($w, 1),
                            'height' => $h ? round($h, 1) : null,
                            'bmi' => $bmiVal,
                            'notes' => '',
                            'has_proof' => false
                        ];
                    }
                }
            }
        } catch (Exception $e) {
            // Ignore optional history error
        }
    }

    if (empty($entries) && $currentWeight !== null && $currentWeight > 0) {
        $bmiInfo = ($currentHeight && $currentHeight > 0) ? computeBmiSummary($currentHeight, $currentWeight) : null;
        $entries[] = [
            'date_label' => 'Current Profile',
            'raw_date' => null,
            'weight' => round((float)$currentWeight, 1),
            'height' => $currentHeight ? round((float)$currentHeight, 1) : null,
            'bmi' => $bmiInfo ? $bmiInfo['bmi'] : null,
            'notes' => 'Baseline metric from profile',
            'has_proof' => true
        ];
    }

    $count = count($entries);
    for ($i = 0; $i < $count; $i++) {
        $prevEntry = ($i + 1 < $count) ? $entries[$i + 1] : null;
        $leg = evaluateResultLegitimacy(
            $prevEntry ? (float)$prevEntry['weight'] : null,
            $prevEntry ? ($prevEntry['raw_date'] ?? null) : null,
            (float)$entries[$i]['weight'],
            $entries[$i]['raw_date'] ?? null,
            0.0,
            (bool)$entries[$i]['has_proof']
        );
        $entries[$i]['legitimacy_label'] = ($prevEntry === null)
            ? 'Baseline'
            : ($leg['badge_tone'] === 'alert' ? 'Flagged' : 'Realistic');
        $entries[$i]['legitimacy_tone'] = $leg['badge_tone'];
    }

    return $entries;
}

function evaluateProgressMonitor($goalText, $startWeight, $currentWeight, $adherencePct) {
    $goalCode = normalizeDashboardGoalCode($goalText);
    $weightDelta = ($startWeight !== null && $currentWeight !== null)
        ? round((float)$currentWeight - (float)$startWeight, 1)
        : null;

    $status = 'Needs Check-In';
    $tone = 'neutral';
    $guidance = 'Log your current weight and complete planned meals to track your progress accurately.';

    if ($weightDelta !== null) {
        if ($goalCode === 'lose') {
            if ($weightDelta <= -0.3 && $adherencePct >= 60) {
                $status = 'Progressing Well';
                $tone = 'good';
                $guidance = "Great momentum: weight changed by {$weightDelta} kg with {$adherencePct}% meal adherence toward weight loss.";
            } elseif ($weightDelta > 0.5) {
                $status = 'Needs Adjustment';
                $tone = 'alert';
                $guidance = "Weight moved by +{$weightDelta} kg; review portion sizes, daily calories, or message a nutritionist.";
            } else {
                $status = 'Steady / Monitoring';
                $tone = 'steady';
                $guidance = "Weight delta is {$weightDelta} kg with {$adherencePct}% meal adherence. Stay consistent with your meal plan.";
            }
        } elseif ($goalCode === 'gain') {
            if ($weightDelta >= 0.3 && $adherencePct >= 60) {
                $status = 'Progressing Well';
                $tone = 'good';
                $guidance = "Steady progress: weight increased by +{$weightDelta} kg with {$adherencePct}% meal adherence.";
            } elseif ($weightDelta < -0.5) {
                $status = 'Needs Adjustment';
                $tone = 'alert';
                $guidance = "Weight dropped by {$weightDelta} kg; check calorie intake and meal completion.";
            } else {
                $status = 'Steady / Monitoring';
                $tone = 'steady';
                $guidance = "Weight delta is {$weightDelta} kg with {$adherencePct}% meal adherence. Keep up your daily meals.";
            }
        } else {
            if (abs($weightDelta) <= 0.8 && $adherencePct >= 60) {
                $status = 'On Track (Maintaining)';
                $tone = 'good';
                $guidance = "Your weight is staying stable ({$weightDelta} kg change) with {$adherencePct}% meal adherence.";
            } elseif (abs($weightDelta) > 0.8) {
                $status = 'Needs Adjustment';
                $tone = 'alert';
                $guidance = "Weight shifted by {$weightDelta} kg from baseline; check daily calorie balance and meal adherence.";
            } else {
                $status = 'Steady / Monitoring';
                $tone = 'steady';
                $guidance = "Weight delta is {$weightDelta} kg with {$adherencePct}% meal adherence. Keep logging consistently.";
            }
        }
    } elseif ($adherencePct > 0) {
        $status = $adherencePct >= 70 ? 'Active on Meal Plan' : 'Steady / Monitoring';
        $tone = $adherencePct >= 70 ? 'good' : 'steady';
        $guidance = "Meal adherence is at {$adherencePct}%. Log your current weight to monitor body metric trends.";
    }

    return [
        'status' => $status,
        'tone' => $tone,
        'weight_delta' => $weightDelta,
        'adherence_pct' => $adherencePct,
        'guidance' => $guidance
    ];
}

function normalizeMealImageUrl($rawImg) {
    $img = trim((string)$rawImg);
    if ($img === '') {
        return 'https://images.unsplash.com/photo-1546069901-ba9599a7e63c?auto=format&fit=crop&w=800&q=80';
    }
    if (strpos($img, 'http://') === 0 || strpos($img, 'https://') === 0 || strpos($img, '/') === 0) {
        return $img;
    }
    if (strpos($img, '../') === 0) {
        return $img;
    }
    if (strpos($img, 'uploads/') === 0) {
        return '../' . $img;
    }
    return '../uploads/meals/' . $img;
}

function estimateCarbsAndFats($calories, $goal, $title = '', $description = '') {
    $kcal = max(50, (int)$calories);
    $text = strtolower($goal . ' ' . $title . ' ' . $description);

    $carbRatio = 0.45;
    $fatRatio = 0.30;

    if (strpos($text, 'keto') !== false || strpos($text, 'low carb') !== false || strpos($text, 'low-carb') !== false) {
        $carbRatio = 0.08;
        $fatRatio = 0.68;
    } elseif (strpos($text, 'muscle') !== false || strpos($text, 'high protein') !== false) {
        $carbRatio = 0.40;
        $fatRatio = 0.25;
    } elseif (strpos($text, 'weight loss') !== false || strpos($text, 'fat loss') !== false) {
        $carbRatio = 0.35;
        $fatRatio = 0.28;
    }

    return [
        'carbs' => max(1, (int)round(($kcal * $carbRatio) / 4)),
        'fats' => max(1, (int)round(($kcal * $fatRatio) / 9))
    ];
}

function buildMealCacheKey($mealId, $title, $goal) {
    $normTitle = strtolower(preg_replace('/\s+/', ' ', trim($title)));
    $normGoal = strtolower(preg_replace('/\s+/', ' ', trim($goal)));
    if ((int)$mealId > 0) {
        return 'plan_en_v2_' . (int)$mealId . '_' . md5($normTitle . '|' . $normGoal);
    }
    return 'meal_en_v2_' . md5($normTitle . '|' . $normGoal);
}

function getSharedInstructionCacheFile() {
    $dir = __DIR__ . '/../cache';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir . '/meal_instructions_cache.json';
}

function readSharedInstructionCache($cacheKey) {
    $file = getSharedInstructionCacheFile();
    if (!file_exists($file)) {
        return null;
    }
    $fp = @fopen($file, 'r');
    if (!$fp) {
        return null;
    }
    @flock($fp, LOCK_SH);
    $raw = stream_get_contents($fp);
    @flock($fp, LOCK_UN);
    @fclose($fp);

    $data = json_decode((string)$raw, true);
    if (is_array($data) && !empty($data[$cacheKey]['instructions'])) {
        return (string)$data[$cacheKey]['instructions'];
    }
    return null;
}

function writeSharedInstructionCache($cacheKey, $instructions) {
    if (trim((string)$instructions) === '') {
        return;
    }
    $file = getSharedInstructionCacheFile();
    $fp = @fopen($file, 'c+');
    if (!$fp) {
        return;
    }
    if (@flock($fp, LOCK_EX)) {
        rewind($fp);
        $raw = stream_get_contents($fp);
        $data = json_decode((string)$raw, true);
        if (!is_array($data)) {
            $data = [];
        }
        $data[$cacheKey] = [
            'instructions' => (string)$instructions,
            'updated_at' => date('c')
        ];
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        fflush($fp);
        @flock($fp, LOCK_UN);
    }
    @fclose($fp);
}

function saveInstructionsToMealTable($conn, $mealId, $instructions) {
    if ((int)$mealId <= 0 || trim((string)$instructions) === '') {
        return;
    }
    $candidateTables = ['meal_plans', 'meals', 'diet_plans'];
    foreach ($candidateTables as $tbl) {
        if (!dbTableExists($conn, $tbl)) {
            continue;
        }
        $cols = dbTableColumns($conn, $tbl);
        $instCol = pickFirstCol($cols, ['instructions', 'cooking_instructions', 'recipe_steps', 'preparation'], null);
        $idCol = pickFirstCol($cols, ['id', 'meal_id', 'plan_id'], null);
        if ($instCol && $idCol) {
            try {
                $stmt = $conn->prepare("UPDATE \"{$tbl}\" SET \"{$instCol}\" = ? WHERE \"{$idCol}\" = ?");
                $stmt->execute([$instructions, (int)$mealId]);
                return;
            } catch (Exception $e) {
                // Ignore if column is read-only or not applicable
            }
        }
    }
}

function buildFallbackCookingInstructions($title, $goal, $description) {
    $cleanTitle = trim($title) !== '' ? trim($title) : 'Meal Plan';
    $cleanGoal = trim($goal) !== '' ? trim($goal) : 'Balanced Nutrition';
    $steps = [
        "1. Prepare Ingredients: Wash and prep all ingredients for {$cleanTitle} ({$cleanGoal}) before cooking.",
        "2. Chop Evenly: Cut vegetables, proteins, and other ingredients into uniform pieces for even cooking.",
        "3. Heat Pan: Warm a skillet or baking dish over medium heat with a light amount of oil or cooking spray.",
        "4. Cook Main Ingredients: Cook the primary ingredients until lightly browned or tender, then add the remaining items.",
        "5. Season & Serve: Season to taste while keeping excess salt or heavy sauces in check, then serve warm."
    ];
    if (trim($description) !== '') {
        $steps[0] = "1. Prepare Ingredients: Gather and prep ingredients for {$cleanTitle} ({$description}).";
    }
    return implode("\n", $steps);
}

function generateCookingInstructionsWithAI($title, $goal, $calories, $carbs, $fats, $description) {
    $apiKey = getenv('OPENAI_API_KEY') ?: ($_ENV['OPENAI_API_KEY'] ?? (defined('OPENAI_API_KEY') ? OPENAI_API_KEY : ''));
    if (empty($apiKey) || !function_exists('curl_init')) {
        return buildFallbackCookingInstructions($title, $goal, $description);
    }

    $prompt = "Create clear, concise, and easy-to-follow step-by-step cooking instructions (4 to 6 numbered steps) in English for this meal plan:\n"
        . "Meal Name: {$title}\n"
        . "Goal/Category: {$goal}\n"
        . "Calories: {$calories} kcal/day\n"
        . "Carbs: {$carbs}g | Fats: {$fats}g\n"
        . "Description: {$description}";

    $payload = [
        'model' => 'gpt-4o-mini',
        'temperature' => 0.3,
        'max_tokens' => 350,
        'messages' => [
            ['role' => 'system', 'content' => 'You are a helpful culinary and nutrition assistant. Always respond strictly in clear English with numbered steps and no extra intro or outro.'],
            ['role' => 'user', 'content' => $prompt]
        ]
    ];

    $ch = curl_init('https://api.openai.com/v1/chat/completions');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 12);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $apiKey
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode >= 200 && $httpCode < 300 && $response) {
        $json = json_decode($response, true);
        $content = trim((string)($json['choices'][0]['message']['content'] ?? ''));
        if ($content !== '') {
            return str_replace('**', '', $content);
        }
    }

    return buildFallbackCookingInstructions($title, $goal, $description);
}

if (isset($_GET['action']) && $_GET['action'] === 'ai_instructions') {
    header('Content-Type: application/json');
    $mealId = (int)($_POST['meal_id'] ?? $_GET['meal_id'] ?? 0);
    $title = trim((string)($_POST['title'] ?? $_GET['title'] ?? 'Meal Plan'));
    $goal = trim((string)($_POST['goal'] ?? $_GET['goal'] ?? 'General Wellness'));
    $calories = (int)($_POST['calories'] ?? $_GET['calories'] ?? 350);
    $carbs = (int)($_POST['carbs'] ?? $_GET['carbs'] ?? 0);
    $fats = (int)($_POST['fats'] ?? $_GET['fats'] ?? 0);
    $description = trim((string)($_POST['description'] ?? $_GET['description'] ?? ''));
    $existingInstructions = trim((string)($_POST['existing_instructions'] ?? ''));

    if ($carbs <= 0 || $fats <= 0) {
        $est = estimateCarbsAndFats($calories, $goal, $title, $description);
        if ($carbs <= 0) $carbs = $est['carbs'];
        if ($fats <= 0) $fats = $est['fats'];
    }

    $cacheKey = buildMealCacheKey($mealId, $title, $goal);

    if ($existingInstructions !== '') {
        $cleanExisting = str_replace('**', '', $existingInstructions);
        writeSharedInstructionCache($cacheKey, $cleanExisting);
        echo json_encode([
            'ok' => true,
            'cached' => true,
            'instructions' => $cleanExisting
        ]);
        exit;
    }

    $cachedInstructions = readSharedInstructionCache($cacheKey);
    if ($cachedInstructions !== null && trim($cachedInstructions) !== '') {
        echo json_encode([
            'ok' => true,
            'cached' => true,
            'instructions' => str_replace('**', '', $cachedInstructions)
        ]);
        exit;
    }

    $generated = generateCookingInstructionsWithAI($title, $goal, $calories, $carbs, $fats, $description);
    writeSharedInstructionCache($cacheKey, $generated);
    saveInstructionsToMealTable($conn, $mealId, $generated);

    echo json_encode([
        'ok' => true,
        'cached' => false,
        'instructions' => $generated
    ]);
    exit;
}

function fetchLatestMealPlans($conn, $limit = 12) {
    $candidateTables = ['meal_plans', 'meals', 'diet_plans'];
    $targetTable = null;
    foreach ($candidateTables as $tbl) {
        if (dbTableExists($conn, $tbl)) {
            $targetTable = $tbl;
            break;
        }
    }

    if (!$targetTable) {
        return [];
    }

    $cols = dbTableColumns($conn, $targetTable);
    if (empty($cols)) {
        return [];
    }

    $idCol = pickFirstCol($cols, ['id', 'meal_id', 'plan_id'], $cols[0]);
    $titleCol = pickFirstCol($cols, ['title', 'name', 'meal_name', 'plan_name'], null);
    $goalCol = pickFirstCol($cols, ['goal', 'category', 'diet_type', 'tag'], null);
    $descCol = pickFirstCol($cols, ['description', 'details', 'summary', 'notes'], null);
    $kcalCol = pickFirstCol($cols, ['calories', 'kcal', 'daily_calories', 'calorie_count'], null);
    $carbsCol = pickFirstCol($cols, ['carbs', 'carbohydrates', 'total_carbs', 'carb_grams'], null);
    $fatsCol = pickFirstCol($cols, ['fats', 'fat', 'total_fat', 'fat_grams'], null);
    $imgCol = pickFirstCol($cols, ['image_url', 'image', 'photo', 'thumbnail', 'img'], null);
    $instCol = pickFirstCol($cols, ['instructions', 'cooking_instructions', 'recipe_steps', 'preparation'], null);
    $createdCol = pickFirstCol($cols, ['created_at', 'updated_at', $idCol], $idCol);

    $selectParts = ["\"{$idCol}\" AS meal_id"];
    $selectParts[] = $titleCol ? "\"{$titleCol}\" AS title" : "'Balanced Meal Plan' AS title";
    $selectParts[] = $goalCol ? "\"{$goalCol}\" AS goal" : "'Weight Loss' AS goal";
    $selectParts[] = $descCol ? "\"{$descCol}\" AS description" : "'Personalized nutrition plan tailored to your daily goals.' AS description";
    $selectParts[] = $kcalCol ? "\"{$kcalCol}\" AS calories" : "350 AS calories";
    $selectParts[] = $carbsCol ? "\"{$carbsCol}\" AS carbs" : "NULL AS carbs";
    $selectParts[] = $fatsCol ? "\"{$fatsCol}\" AS fats" : "NULL AS fats";
    $selectParts[] = $imgCol ? "\"{$imgCol}\" AS image_path" : "'' AS image_path";
    $selectParts[] = $instCol ? "\"{$instCol}\" AS saved_instructions" : "'' AS saved_instructions";

    $sql = "SELECT " . implode(', ', $selectParts) . " FROM \"{$targetTable}\" ORDER BY \"{$createdCol}\" DESC, \"{$idCol}\" DESC LIMIT " . (int)$limit;
    $stmt = $conn->query($sql);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $formatted = [];
    foreach ($rows as $r) {
        $mealId = (int)($r['meal_id'] ?? 0);
        $title = trim((string)($r['title'] ?? 'Meal Plan')) ?: 'Meal Plan';
        $goal = trim((string)($r['goal'] ?? 'General Wellness')) ?: 'General Wellness';
        $description = trim((string)($r['description'] ?? 'Nutrition plan created for your daily routine.'));

        $rawKcal = $r['calories'] ?? 0;
        $kcalNum = is_numeric($rawKcal) ? (int)$rawKcal : (int)preg_replace('/[^0-9]/', '', (string)$rawKcal);
        $calories = $kcalNum > 0 ? $kcalNum : 350;

        $estimated = estimateCarbsAndFats($calories, $goal, $title, $description);

        $rawCarbs = $r['carbs'] ?? null;
        $carbsNum = ($rawCarbs !== null && $rawCarbs !== '')
            ? (is_numeric($rawCarbs) ? (int)$rawCarbs : (int)preg_replace('/[^0-9]/', '', (string)$rawCarbs))
            : 0;
        $carbs = $carbsNum > 0 ? $carbsNum : $estimated['carbs'];

        $rawFats = $r['fats'] ?? null;
        $fatsNum = ($rawFats !== null && $rawFats !== '')
            ? (is_numeric($rawFats) ? (int)$rawFats : (int)preg_replace('/[^0-9]/', '', (string)$rawFats))
            : 0;
        $fats = $fatsNum > 0 ? $fatsNum : $estimated['fats'];

        $savedInstructions = str_replace('**', '', trim((string)($r['saved_instructions'] ?? '')));
        if ($savedInstructions === '') {
            $cacheKey = buildMealCacheKey($mealId, $title, $goal);
            $cached = readSharedInstructionCache($cacheKey);
            if ($cached !== null) {
                $savedInstructions = str_replace('**', '', $cached);
            }
        }

        $formatted[] = [
            'id' => $mealId,
            'title' => $title,
            'goal' => $goal,
            'description' => $description,
            'calories' => $calories,
            'carbs' => $carbs,
            'fats' => $fats,
            'image' => normalizeMealImageUrl($r['image_path'] ?? ''),
            'instructions' => $savedInstructions
        ];
    }

    return $formatted;
}

if (isset($_GET['action']) && $_GET['action'] === 'latest_meals') {
    header('Content-Type: application/json');
    try {
        $meals = fetchLatestMealPlans($conn, 12);
        $topId = !empty($meals) ? $meals[0]['id'] : 0;
        echo json_encode([
            'ok' => true,
            'top_id' => $topId,
            'count' => count($meals),
            'meals' => $meals
        ]);
    } catch (Exception $e) {
        echo json_encode(['ok' => false, 'meals' => []]);
    }
    exit;
}

$progressFlashSuccess = "";
$progressFlashError = "";

$userCols = dbTableColumns($conn, 'users');
$heightCol = pickFirstCol($userCols, ['height', 'height_cm'], null);
$weightCol = pickFirstCol($userCols, ['weight', 'weight_kg'], null);
$bmiCol = pickFirstCol($userCols, ['bmi'], null);
$bmiCatCol = pickFirstCol($userCols, ['bmi_category'], null);
$goalCol = pickFirstCol($userCols, ['goal'], null);
$ageCol = pickFirstCol($userCols, ['age'], null);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['log_progress_checkin'])) {
    $weightRaw = trim((string)($_POST['checkin_weight'] ?? ''));
    $heightRaw = trim((string)($_POST['checkin_height'] ?? ''));
    $notesRaw = trim((string)($_POST['checkin_notes'] ?? ''));

    if ($weightRaw === '' || !is_numeric($weightRaw) || (float)$weightRaw < 20 || (float)$weightRaw > 400) {
        $progressFlashError = "Please enter a valid weight between 20 kg and 400 kg.";
    } elseif ($heightRaw !== '' && (!is_numeric($heightRaw) || (float)$heightRaw < 50 || (float)$heightRaw > 260)) {
        $progressFlashError = "Height must be between 50 cm and 260 cm.";
    } else {
        $newWeight = round((float)$weightRaw, 2);
        $newHeight = ($heightRaw !== '') ? round((float)$heightRaw, 2) : null;

        $curStmt = $conn->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
        $curStmt->execute([$user_id]);
        $curRow = $curStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $effectiveHeight = $newHeight;
        if ($effectiveHeight === null && $heightCol && isset($curRow[$heightCol]) && is_numeric($curRow[$heightCol]) && (float)$curRow[$heightCol] > 0) {
            $effectiveHeight = (float)$curRow[$heightCol];
        }
        $rowAge = ($ageCol && isset($curRow[$ageCol]) && is_numeric($curRow[$ageCol])) ? (int)$curRow[$ageCol] : 0;

        $bmiInfo = ($effectiveHeight && $effectiveHeight > 0) ? computeBmiSummary($effectiveHeight, $newWeight, $rowAge) : null;

        $setParts = [];
        $params = [];

        if ($weightCol) {
            $setParts[] = "\"{$weightCol}\" = ?";
            $params[] = $newWeight;
        }
        if ($newHeight !== null && $heightCol) {
            $setParts[] = "\"{$heightCol}\" = ?";
            $params[] = $newHeight;
        }
        if ($bmiCol) {
            $setParts[] = "\"{$bmiCol}\" = ?";
            $params[] = $bmiInfo ? (float)$bmiInfo['bmi'] : null;
        }
        if ($bmiCatCol) {
            $setParts[] = "\"{$bmiCatCol}\" = ?";
            $params[] = $bmiInfo ? $bmiInfo['category'] : null;
        }
        if ($goalCol && $bmiInfo && !empty($bmiInfo['goal_code'])) {
            $setParts[] = "\"{$goalCol}\" = ?";
            $params[] = $bmiInfo['goal_code'];
        }

        try {
            if (!empty($setParts)) {
                $params[] = $user_id;
                $upd = $conn->prepare("UPDATE users SET " . implode(', ', $setParts) . " WHERE id = ?");
                $upd->execute($params);
            }

            if ($bmiInfo && dbTableExists($conn, 'bmi_history')) {
                try {
                    $histCols = dbTableColumns($conn, 'bmi_history');
                    if (in_array('user_id', $histCols, true) && in_array('bmi', $histCols, true)) {
                        $insCols = ['user_id', 'bmi'];
                        $insVals = [$user_id, (float)$bmiInfo['bmi']];
                        if (in_array('weight', $histCols, true)) { $insCols[] = 'weight'; $insVals[] = $newWeight; }
                        elseif (in_array('weight_kg', $histCols, true)) { $insCols[] = 'weight_kg'; $insVals[] = $newWeight; }
                        if ($effectiveHeight !== null) {
                            if (in_array('height', $histCols, true)) { $insCols[] = 'height'; $insVals[] = $effectiveHeight; }
                            elseif (in_array('height_cm', $histCols, true)) { $insCols[] = 'height_cm'; $insVals[] = $effectiveHeight; }
                        }
                        if (in_array('bmi_category', $histCols, true)) {
                            $insCols[] = 'bmi_category';
                            $insVals[] = $bmiInfo['category'];
                        }
                        $ph = implode(', ', array_fill(0, count($insCols), '?'));
                        $histStmt = $conn->prepare("INSERT INTO \"bmi_history\" (" . implode(', ', $insCols) . ") VALUES ({$ph})");
                        $histStmt->execute($insVals);
                    }
                } catch (Exception $e) {
                    // Ignore optional bmi_history insert error
                }
            }

            if (dbTableExists($conn, 'progress_logs')) {
                try {
                    $pCols = dbTableColumns($conn, 'progress_logs');
                    $pUserCol = pickFirstCol($pCols, ['user_id'], null);
                    $pWeightCol = pickFirstCol($pCols, ['weight_kg', 'weight'], null);
                    if ($pUserCol && $pWeightCol) {
                        $insCols = [$pUserCol, $pWeightCol];
                        $insVals = [$user_id, $newWeight];
                        $pHeightCol = pickFirstCol($pCols, ['height_cm', 'height'], null);
                        if ($pHeightCol && $effectiveHeight !== null) {
                            $insCols[] = $pHeightCol;
                            $insVals[] = $effectiveHeight;
                        }
                        if (in_array('bmi', $pCols, true) && $bmiInfo) {
                            $insCols[] = 'bmi';
                            $insVals[] = (float)$bmiInfo['bmi'];
                        }
                        $pNotesCol = pickFirstCol($pCols, ['notes', 'note', 'remarks'], null);
                        if ($pNotesCol && $notesRaw !== '') {
                            $insCols[] = $pNotesCol;
                            $insVals[] = $notesRaw;
                        }
                        $ph = implode(', ', array_fill(0, count($insCols), '?'));
                        $pStmt = $conn->prepare("INSERT INTO \"progress_logs\" (" . implode(', ', $insCols) . ") VALUES ({$ph})");
                        $pStmt->execute($insVals);
                    }
                } catch (Exception $e) {
                    // Ignore optional progress_logs insert error
                }
            }

            $progressFlashSuccess = "Progress check-in saved (" . number_format($newWeight, 1) . " kg" . ($bmiInfo ? ", BMI " . $bmiInfo['bmi'] . ", Goal: " . $bmiInfo['goal_label'] : "") . ($notesRaw !== '' ? ", note attached" : "") . ").";
        } catch (Exception $e) {
            $progressFlashError = "Unable to save progress check-in right now.";
        }
    }
}

$stmt = $conn->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$user_id]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$user) {
    session_destroy();
    header("Location: ../auth/login.php?error=user_not_found");
    exit;
}

$userAgeVal = ($ageCol && isset($user[$ageCol]) && is_numeric($user[$ageCol])) ? (int)$user[$ageCol] : 0;
$currentHeightVal = ($heightCol && isset($user[$heightCol]) && is_numeric($user[$heightCol]) && (float)$user[$heightCol] > 0)
    ? (float)$user[$heightCol]
    : null;
$currentWeightVal = ($weightCol && isset($user[$weightCol]) && is_numeric($user[$weightCol]) && (float)$user[$weightCol] > 0)
    ? (float)$user[$weightCol]
    : null;
$currentBmiInfo = ($currentHeightVal && $currentWeightVal)
    ? computeBmiSummary($currentHeightVal, $currentWeightVal, $userAgeVal)
    : null;

$adherenceInfo = evaluateMealAdherence($user);
$historyEntries = fetchProgressHistory($conn, $user_id, $currentWeightVal, $currentHeightVal);

$startWeightVal = $currentWeightVal;
if (!empty($historyEntries)) {
    $oldestEntry = end($historyEntries);
    if (isset($oldestEntry['weight']) && is_numeric($oldestEntry['weight']) && (float)$oldestEntry['weight'] > 0) {
        $startWeightVal = (float)$oldestEntry['weight'];
    }
    reset($historyEntries);
}

$userGoalCode = $currentBmiInfo ? $currentBmiInfo['goal_code'] : normalizeDashboardGoalCode($user['goal'] ?? 'maintain');
$userGoalText = formatDashboardGoalLabel($userGoalCode);

if ($goalCol && $currentBmiInfo && normalizeDashboardGoalCode($user['goal'] ?? '') !== $userGoalCode) {
    try {
        $syncGoalStmt = $conn->prepare("UPDATE users SET \"{$goalCol}\" = ? WHERE id = ?");
        $syncGoalStmt->execute([$userGoalCode, $user_id]);
    } catch (Exception $e) {
        // Ignore optional sync error
    }
}

$progressSummary = evaluateProgressMonitor($userGoalCode, $startWeightVal, $currentWeightVal, $adherenceInfo['adherence_pct']);

$prevEntryForLatest = (count($historyEntries) > 1) ? $historyEntries[1] : null;
$latestEntryForProof = !empty($historyEntries) ? $historyEntries[0] : null;
$latestHasProof = $latestEntryForProof ? (bool)$latestEntryForProof['has_proof'] : false;

$legitimacySummary = evaluateResultLegitimacy(
    $prevEntryForLatest ? (float)$prevEntryForLatest['weight'] : null,
    $prevEntryForLatest ? ($prevEntryForLatest['raw_date'] ?? null) : null,
    $currentWeightVal !== null ? (float)$currentWeightVal : 0.0,
    $latestEntryForProof ? ($latestEntryForProof['raw_date'] ?? null) : null,
    $adherenceInfo['adherence_pct'],
    $latestHasProof
);

$unread_count = 0;
$latest_message = null;
$latest_meals = [];

try {
    $count_stmt = $conn->prepare("SELECT COUNT(*) as total FROM messages WHERE receiver_id = ? AND status = 0");
    $count_stmt->execute([$user_id]);
    $row = $count_stmt->fetch();
    if ($row) {
        $unread_count = (int)$row['total'];
    }

    $msg_stmt = $conn->prepare("
        SELECT m.*, n.fullname as sender_name 
        FROM messages m 
        JOIN nutritionist n ON m.sender_id = n.id 
        WHERE m.receiver_id = ? 
        ORDER BY m.created_at DESC 
        LIMIT 1
    ");
    $msg_stmt->execute([$user_id]);
    $latest_message = $msg_stmt->fetch();
} catch (Exception $e) {
    $unread_count = 0;
}

try {
    $latest_meals = fetchLatestMealPlans($conn, 12);
} catch (Exception $e) {
    $latest_meals = [];
}

$totalMealPages = max(1, (int)ceil(count($latest_meals) / 3));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>AI-Based Diet & Nutritional Planner - Dashboard</title>
<link rel="icon" href="data:image/svg+xml,<svg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 100 100%22><text y=%22.9em%22 font-size=%2290%22>🥗</text></svg>">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">

<style nonce="<?= htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') ?>">
:root{
  --navy:#173b32;
  --navy-2:#245848;
  --green:#3b8f63;
  --green-dark:#128052;
  --green-soft:#e8f5ed;
  --cream:#f7faf6;
  --card:#ffffff;
  --text:#193028;
  --muted:#6c7b75;
  --border:#e3ebe6;
  --shadow:0 10px 30px rgba(27,61,48,.08);
  --radius:18px;
  --danger:#dc2626;
}
*{box-sizing:border-box}
html{scroll-behavior:smooth}
body{
  margin:0;
  font-family:Inter,ui-sans-serif,system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",Arial,sans-serif;
  background:var(--cream);
  color:var(--text);
}
button,a{font:inherit}
a{color:inherit}
.app{min-height:100vh;display:flex;position:relative;}
.sidebar{
  width:260px;
  flex:0 0 260px;
  min-height:100vh;
  position:sticky;
  top:0;
  align-self:flex-start;
  background:linear-gradient(180deg,var(--navy),#123027);
  color:#fff;
  padding:24px 18px;
  display:flex;
  flex-direction:column;
  transition:transform .25s ease;
  z-index:20;
}
.brand{
  display:flex;align-items:center;gap:12px;
  padding:6px 10px 28px;
}
.brand-icon{
  width:42px;height:42px;border-radius:13px;
  display:grid;place-items:center;background:rgba(255,255,255,.12);
  font-size:23px;
}
.brand strong{display:block;font-size:17px}
.brand span{display:block;color:#b9d5ca;font-size:12px;margin-top:2px}
.nav-label{
  padding:0 12px 8px;color:#9fc2b4;
  text-transform:uppercase;letter-spacing:.11em;font-size:10px;font-weight:800;
}
.nav{display:grid;gap:6px}
.nav a{
  display:flex;align-items:center;gap:12px;
  text-decoration:none;padding:13px 12px;border-radius:12px;
  color:#d9ebe4;font-size:14px;font-weight:650;
  transition:background .2s,transform .2s;
  position:relative;
}
.nav a:hover{background:rgba(255,255,255,.09);transform:translateX(2px)}
.nav a.active{background:rgba(255,255,255,.14);color:#fff}
.nav-icon{width:24px;text-align:center;font-size:17px}

.nav-badge{
  margin-left:auto;
  background:var(--danger);
  color:#fff;
  font-size:11px;
  font-weight:800;
  padding:2px 8px;
  border-radius:999px;
}

.sidebar-bottom{margin-top:auto;border-top:1px solid rgba(255,255,255,.1);padding-top:16px}
.sidebar-bottom a.logout{
  display:flex;align-items:center;gap:12px;text-decoration:none;padding:13px 12px;
  border-radius:12px;color:#f8d7da;font-size:14px;font-weight:650;
  transition:background .2s,transform .2s;
}
.sidebar-bottom a.logout:hover{background:rgba(220,53,69,.2);transform:translateX(2px)}

/* LOGOUT MODAL STYLES */
.logout-modal-overlay {
  position: fixed; inset: 0; background: rgba(23, 59, 50, 0.5); backdrop-filter: blur(4px);
  display: flex; align-items: center; justify-content: center; z-index: 9999;
  opacity: 0; visibility: hidden; transition: opacity 0.25s ease, visibility 0.25s ease;
}
.logout-modal-overlay.active { opacity: 1; visibility: visible; }
.logout-modal-card {
  background: #ffffff; width: 90%; max-width: 380px; border-radius: 20px; padding: 28px 24px;
  text-align: center; box-shadow: 0 20px 40px rgba(0, 0, 0, 0.2); transform: scale(0.85);
  transition: transform 0.25s cubic-bezier(0.175, 0.885, 0.32, 1.275);
}
.logout-modal-overlay.active .logout-modal-card { transform: scale(1); }
.logout-modal-icon {
  width: 56px; height: 56px; background: #fff3f1; color: #b42318; font-size: 26px;
  border-radius: 50%; display: grid; place-items: center; margin: 0 auto 16px;
}
.logout-modal-card h3 { margin: 0 0 8px; font-size: 20px; font-weight: 700; color: var(--text); }
.logout-modal-card p { margin: 0 0 24px; font-size: 14px; color: var(--muted); line-height: 1.5; }
.logout-modal-actions { display: flex; gap: 12px; }
.btn-modal-cancel {
  flex: 1; height: 44px; background: var(--cream); color: var(--text); border: 1px solid var(--border);
  border-radius: 12px; font-weight: 650; font-size: 14px; cursor: pointer; transition: background 0.2s;
}
.btn-modal-cancel:hover { background: var(--green-soft); }
.btn-modal-logout {
  flex: 1; height: 44px; background: #b42318; color: #ffffff; border: none; border-radius: 12px;
  font-weight: 650; font-size: 14px; display: inline-flex; align-items: center; justify-content: center;
  text-decoration: none; transition: background 0.2s, transform 0.2s;
}
.btn-modal-logout:hover { background: #901c12; transform: translateY(-1px); }

.main{min-width:0;flex:1;padding:26px clamp(18px,4vw,48px) 48px}
.topbar{display:flex;align-items:center;justify-content:space-between;gap:16px;margin-bottom:26px}
.topbar-left{display:flex;align-items:center;gap:12px;}
.menu-btn{
  display:none;border:1px solid var(--border);background:#fff;
  width:44px;height:44px;border-radius:12px;cursor:pointer;color:var(--text);
}
.eyebrow{font-size:12px;font-weight:800;color:var(--green);text-transform:uppercase;letter-spacing:.1em}
.welcome h1{font-size:clamp(25px,3vw,36px);line-height:1.15;margin:5px 0 0;letter-spacing:-.8px}

.profile{
  display:flex;align-items:center;gap:10px;padding:7px 11px 7px 7px;
  background:#fff;border:1px solid var(--border);border-radius:999px;
  text-decoration:none;transition:border-color .2s,box-shadow .2s;
}
.profile:hover{border-color:#b9d5ca;box-shadow:0 4px 12px rgba(27,61,48,.06)}
.avatar{width:34px;height:34px;border-radius:50%;display:grid;place-items:center;background:var(--green-soft);color:var(--green);font-weight:800}
.profile-name{font-size:13px;font-weight:700;max-width:150px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}

.hero{
  background:linear-gradient(135deg,#eaf6ee 0%,#f8fbf7 70%);
  border:1px solid #dcebe1;border-radius:24px;padding:clamp(24px,4vw,38px);
  display:grid;grid-template-columns:minmax(0,1.3fr) minmax(260px,.7fr);
  gap:30px;align-items:center;overflow:hidden;position:relative;
}
.hero h2{font-size:clamp(25px,3.4vw,42px);line-height:1.08;letter-spacing:-1.2px;margin:8px 0 12px;max-width:650px}
.hero p{color:var(--muted);max-width:600px;line-height:1.7;margin:0 0 22px}
.actions{display:flex;flex-wrap:wrap;gap:10px}
.btn{
  display:inline-flex;align-items:center;justify-content:center;gap:8px;
  min-height:46px;padding:0 18px;border-radius:12px;border:1px solid transparent;
  text-decoration:none;font-weight:750;font-size:14px;cursor:pointer;
  transition:transform .2s,box-shadow .2s,background .2s;
}
.btn:hover{transform:translateY(-1px)}
.btn-primary{background:var(--green);color:#fff;box-shadow:0 8px 18px rgba(59,143,99,.2)}
.btn-secondary{background:#fff;color:var(--navy);border-color:var(--border)}

.hero-stat{
  position:relative;z-index:1;background:transparent;border:none;
  border-radius:18px;padding:0;box-shadow:none;text-align:center;
  display:flex;flex-direction:column;align-items:center;justify-content:center;
}
.mascot-container {
  width: 100%;
  max-width: 320px;
  height: 290px;
  margin: 0 auto;
  cursor: pointer;
}
.mascot-container canvas {
  width: 100%;
  height: 100%;
  filter: drop-shadow(0 2px 5px rgba(23, 59, 50, 0.25)) drop-shadow(0 0 1px rgba(0, 0, 0, 0.35));
}
.hero-stat span{display:block;color:var(--muted);font-size:12px;line-height:1.4;margin-top:6px}

.section-title{display:flex;align-items:center;justify-content:space-between;gap:15px;margin:30px 0 14px;flex-wrap:wrap}
.section-title h3{margin:0;font-size:18px}
.section-title p{margin:3px 0 0;color:var(--muted);font-size:13px}

/* PROGRESS MONITOR SECTION */
.progress-banner-alert{
  padding:12px 16px;
  border-radius:12px;
  font-size:13.5px;
  font-weight:650;
  margin-bottom:14px;
}
.progress-banner-alert.success{
  background:#dcfce7;
  color:#166534;
  border:1px solid #bbf7d0;
}
.progress-banner-alert.error{
  background:#fef2f2;
  color:#b91c1c;
  border:1px solid #fecaca;
}
.progress-monitor-card{
  background:var(--card);
  border:1px solid var(--border);
  border-radius:20px;
  padding:22px;
  box-shadow:0 8px 24px rgba(27,61,48,.06);
}
.progress-top-bar{
  display:flex;
  align-items:center;
  justify-content:space-between;
  gap:12px;
  flex-wrap:wrap;
  margin-bottom:16px;
}
.progress-badges-group{
  display:flex;
  align-items:center;
  gap:8px;
  flex-wrap:wrap;
}
.progress-status-pill{
  display:inline-flex;
  align-items:center;
  gap:8px;
  padding:6px 14px;
  border-radius:999px;
  font-size:12.5px;
  font-weight:800;
}
.progress-status-pill.good{background:#dcfce7;color:#15803d;}
.progress-status-pill.steady{background:#e0f2fe;color:#0369a1;}
.progress-status-pill.alert{background:#fef3c7;color:#b45309;}
.progress-status-pill.neutral{background:#f1f5f9;color:#475569;}
.progress-goal-text{
  font-size:13px;
  color:var(--muted);
  font-weight:650;
}
.progress-metrics-grid{
  display:grid;
  grid-template-columns:repeat(3,minmax(0,1fr));
  gap:14px;
  margin-bottom:16px;
}
.progress-metric-box{
  background:var(--cream);
  border:1px solid var(--border);
  border-radius:14px;
  padding:14px 16px;
}
.progress-metric-box small{
  display:block;
  font-size:11px;
  font-weight:800;
  text-transform:uppercase;
  color:var(--muted);
  letter-spacing:.04em;
}
.progress-metric-box strong{
  display:block;
  font-size:20px;
  font-weight:800;
  color:var(--text);
  margin-top:4px;
}
.progress-metric-box span{
  display:block;
  font-size:12px;
  color:var(--muted);
  margin-top:3px;
}
.progress-guidance-box{
  background:#f4f9f6;
  border:1px solid #d9ebe1;
  border-radius:14px;
  padding:12px 16px;
  font-size:13.5px;
  color:var(--text);
  margin-bottom:10px;
  line-height:1.5;
}
.legitimacy-note-box{
  background:#fffbeb;
  border:1px solid #fde68a;
  border-radius:14px;
  padding:11px 16px;
  font-size:12.5px;
  color:#78350f;
  margin-bottom:18px;
  line-height:1.45;
}
.legitimacy-note-box.good{
  background:#f0fdf4;
  border-color:#bbf7d0;
  color:#14532d;
}
.legitimacy-note-box.steady{
  background:#f0f9ff;
  border-color:#bae6fd;
  color:#0c4a6e;
}
.progress-split-grid{
  display:grid;
  grid-template-columns:minmax(0,1fr) minmax(0,1fr);
  gap:18px;
  align-items:start;
}
.checkin-form-box, .history-log-box{
  background:var(--cream);
  border:1px solid var(--border);
  border-radius:16px;
  padding:16px;
}
.checkin-form-box h4, .history-log-box h4{
  margin:0 0 12px;
  font-size:15px;
  font-weight:800;
  color:var(--text);
}
.checkin-fields{
  display:grid;
  grid-template-columns:repeat(2,minmax(0,1fr));
  gap:10px;
  margin-bottom:10px;
}
.checkin-field{
  display:flex;
  flex-direction:column;
  gap:4px;
}
.checkin-field.full{
  grid-column:1 / -1;
}
.checkin-field label{
  font-size:12px;
  font-weight:700;
  color:var(--text);
}
.checkin-field input{
  width:100%;
  padding:9px 12px;
  border-radius:10px;
  border:1px solid var(--border);
  background:#fff;
  color:var(--text);
  font-size:13.5px;
}
.history-table-wrap{
  max-height:220px;
  overflow-y:auto;
}
.history-table{
  width:100%;
  border-collapse:collapse;
  font-size:12.5px;
}
.history-table th, .history-table td{
  padding:8px 6px;
  text-align:left;
  border-bottom:1px solid var(--border);
  vertical-align:top;
}
.history-table th{
  color:var(--muted);
  font-size:11px;
  text-transform:uppercase;
}
.mini-flag{
  display:inline-block;
  padding:2px 8px;
  border-radius:999px;
  font-size:11px;
  font-weight:700;
}
.mini-flag.good{background:#dcfce7;color:#15803d;}
.mini-flag.steady{background:#e0f2fe;color:#0369a1;}
.mini-flag.alert{background:#fef3c7;color:#b45309;}

.meal-controls{
  display:flex;
  align-items:center;
  gap:10px;
}
.live-pill{
  display:inline-flex;align-items:center;gap:6px;
  font-size:12px;font-weight:700;color:#15803d;
  background:#dcfce7;border:1px solid #bbf7d0;
  padding:6px 12px;border-radius:999px;
}
.live-dot{
  width:8px;height:8px;border-radius:50%;background:#16a34a;
  animation:pulseDot 1.8s infinite;
}
@keyframes pulseDot{
  0%,100%{opacity:1;transform:scale(1)}
  50%{opacity:.45;transform:scale(1.25)}
}

.carousel-nav-group{
  display:inline-flex;
  align-items:center;
  gap:8px;
}
.carousel-nav-group.is-hidden{
  display:none;
}
.carousel-btn{
  width:36px;
  height:36px;
  border-radius:10px;
  border:1px solid var(--border);
  background:#fff;
  color:var(--text);
  display:grid;
  place-items:center;
  cursor:pointer;
  font-size:14px;
  font-weight:700;
  box-shadow:0 4px 10px rgba(27,61,48,.05);
  transition:background .18s ease,border-color .18s ease,transform .18s ease,opacity .18s ease;
}
.carousel-btn:hover:not(:disabled){
  background:var(--green-soft);
  border-color:#b7d8c5;
  transform:translateY(-1px);
}
.carousel-btn:disabled{
  opacity:.4;
  cursor:not-allowed;
}
.carousel-page-info{
  font-size:12px;
  font-weight:700;
  color:var(--muted);
  min-width:44px;
  text-align:center;
}

/* 3 CARDS PER VIEW ON DESKTOP */
.meal-plan-grid{
  display:grid;
  grid-template-columns:repeat(3,minmax(0,1fr));
  gap:20px;
}
.meal-plan-card{
  background:var(--card);
  border:1px solid var(--border);
  border-radius:20px;
  overflow:hidden;
  box-shadow:0 8px 24px rgba(27,61,48,.06);
  display:flex;
  flex-direction:column;
  transition:transform .22s ease,box-shadow .22s ease,border-color .22s ease;
}
.meal-plan-card:hover{
  transform:translateY(-4px);
  box-shadow:var(--shadow);
  border-color:#cde0d4;
}
.meal-plan-thumb{
  width:100%;
  height:185px;
  background:#eef5f0;
  overflow:hidden;
}
.meal-plan-thumb img{
  width:100%;
  height:100%;
  object-fit:cover;
  display:block;
}
.meal-plan-body{
  padding:18px;
  display:flex;
  flex-direction:column;
  flex:1;
}
.meal-goal-badge{
  display:inline-block;
  align-self:flex-start;
  background:#e6f4ec;
  color:#15803d;
  font-size:11.5px;
  font-weight:700;
  padding:4px 10px;
  border-radius:8px;
  margin-bottom:10px;
}
.meal-plan-title{
  margin:0 0 6px;
  font-size:19px;
  font-weight:800;
  color:#102019;
}
.meal-plan-desc{
  margin:0 0 14px;
  font-size:13.5px;
  color:var(--muted);
  line-height:1.5;
  display:-webkit-box;
  -webkit-line-clamp:2;
  -webkit-box-orient:vertical;
  overflow:hidden;
  flex:1;
}
.meal-plan-kcal{
  display:inline-flex;
  align-items:center;
  gap:6px;
  font-size:13px;
  font-weight:700;
  color:#1e293b;
  margin-bottom:14px;
}
.btn-view-plan{
  width:100%;
  min-height:42px;
  border:none;
  border-radius:10px;
  background:linear-gradient(135deg,#159962,#0b7c4d);
  color:#fff;
  font-size:14px;
  font-weight:700;
  cursor:pointer;
  display:inline-flex;
  align-items:center;
  justify-content:center;
  gap:8px;
  box-shadow:0 6px 16px rgba(11,124,77,.2);
  transition:transform .2s ease,box-shadow .2s ease;
}
.btn-view-plan:hover{
  transform:translateY(-1px);
  box-shadow:0 9px 20px rgba(11,124,77,.28);
}

.meal-empty-box{
  grid-column:1 / -1;
  background:#fff;
  border:1px dashed #cbd5e1;
  border-radius:18px;
  padding:32px 20px;
  text-align:center;
  color:var(--muted);
}
.meal-empty-title{margin:0 0 8px;font-weight:700;color:var(--text);}
.meal-empty-sub{margin:0;font-size:13px;}

/* VIEW PLAN MODAL */
.plan-modal-overlay{
  position:fixed;inset:0;
  background:rgba(15,23,42,.58);
  backdrop-filter:blur(4px);
  display:none;
  align-items:center;
  justify-content:center;
  padding:18px;
  z-index:9998;
}
.plan-modal-overlay.active{display:flex;}
.plan-modal-card{
  width:100%;
  max-width:560px;
  background:#fff;
  border-radius:22px;
  overflow:hidden;
  box-shadow:0 24px 60px rgba(15,23,42,.28);
  max-height:90vh;
  overflow-y:auto;
}
.plan-modal-hero{
  position:relative;
  height:220px;
  background:#eef5f0;
}
.plan-modal-hero img{
  width:100%;
  height:100%;
  object-fit:cover;
  display:block;
}
.plan-modal-close{
  position:absolute;
  top:12px;
  right:12px;
  width:36px;
  height:36px;
  border-radius:50%;
  border:none;
  background:rgba(255,255,255,.92);
  color:#111827;
  font-size:18px;
  cursor:pointer;
  display:grid;
  place-items:center;
  box-shadow:0 4px 12px rgba(0,0,0,.15);
}
.plan-modal-body{padding:22px 24px 24px;}
.plan-modal-title{margin:8px 0 8px;font-size:22px;font-weight:800;color:#111827;}
.plan-modal-kcal{font-size:14px;font-weight:700;color:#15803d;margin-bottom:12px;display:inline-flex;align-items:center;gap:6px;}

.macro-row{
  display:grid;
  grid-template-columns:repeat(2,minmax(0,1fr));
  gap:10px;
  margin-bottom:14px;
}
.macro-box{
  background:#f4f9f6;
  border:1px solid #d9ebe1;
  border-radius:12px;
  padding:10px 14px;
  display:flex;
  align-items:center;
  justify-content:space-between;
}
.macro-box span{font-size:12.5px;font-weight:700;color:#475569;}
.macro-box strong{font-size:15px;font-weight:800;color:#102019;}

.plan-modal-desc{margin:0 0 14px;font-size:14px;color:#475569;line-height:1.6;white-space:pre-line;}

.instructions-box{
  background:#f8faf9;
  border:1px solid #dce8e1;
  border-radius:14px;
  padding:14px 16px;
  margin-bottom:18px;
}
.instructions-header{
  display:flex;
  align-items:center;
  justify-content:space-between;
  gap:8px;
  margin-bottom:8px;
  font-size:13px;
  font-weight:800;
  color:#173b32;
}
.instructions-tag{
  font-size:11px;
  font-weight:700;
  color:#15803d;
  background:#dcfce7;
  padding:2px 8px;
  border-radius:999px;
}
.instructions-content{
  margin:0;
  font-size:13.5px;
  color:#1e293b;
  line-height:1.6;
  white-space:pre-line;
}
.plan-modal-actions{display:flex;justify-content:flex-end;}

.cards{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px}
.card{
  background:var(--card);border:1px solid var(--border);border-radius:var(--radius);
  padding:22px;box-shadow:0 5px 18px rgba(27,61,48,.04);
  transition:transform .2s,box-shadow .2s,border-color .2s;
}
.card:hover{transform:translateY(-3px);box-shadow:var(--shadow);border-color:#d5e5dc}
.card-top{display:flex;align-items:flex-start;justify-content:space-between;gap:14px}
.card-icon{width:46px;height:46px;border-radius:14px;display:grid;place-items:center;background:var(--green-soft);font-size:22px}
.card h3{margin:15px 0 7px;font-size:19px}
.card p{margin:0;color:var(--muted);line-height:1.6;font-size:14px}
.card .btn{margin-top:19px}

.quick-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
.quick{
  background:#fff;border:1px solid var(--border);border-radius:15px;padding:17px;
  text-decoration:none;display:block;transition:transform .2s,border-color .2s;
}
.quick:hover{transform:translateY(-2px);border-color:#cbded4}
.quick b{font-size:14px}
.quick span{display:block;color:var(--muted);font-size:12px;margin-top:5px;line-height:1.5}

/* LOWER-RIGHT NOTIFICATION TOAST */
.bottom-right-toast {
  position: fixed;
  bottom: 24px;
  right: 24px;
  width: 320px;
  background: #ffffff;
  border: 1px solid var(--border);
  border-radius: 16px;
  box-shadow: 0 12px 35px rgba(27, 61, 48, 0.15);
  padding: 16px;
  z-index: 998;
  display: flex;
  flex-direction: column;
  gap: 10px;
  animation: slideUpToast 0.3s ease-out;
}
.bottom-right-toast.closing {
  opacity: 0;
  transform: translateY(10px);
  transition: opacity 0.2s ease, transform 0.2s ease;
}

@keyframes slideUpToast {
  from {
    opacity: 0;
    transform: translateY(20px);
  }
  to {
    opacity: 1;
    transform: translateY(0);
  }
}

.toast-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.toast-title-group {
  display: flex;
  align-items: center;
  gap: 8px;
}

.toast-icon {
  width: 32px;
  height: 32px;
  background: var(--green-soft);
  color: var(--green);
  border-radius: 8px;
  display: grid;
  place-items: center;
  font-size: 15px;
}

.toast-title-group strong {
  font-size: 14px;
  color: var(--text);
}

.toast-close {
  background: transparent;
  border: none;
  font-size: 16px;
  color: var(--muted);
  cursor: pointer;
  padding: 0;
  line-height: 1;
}
.toast-close:hover {
  color: var(--text);
}

.toast-body {
  font-size: 13px;
  color: var(--muted);
  line-height: 1.4;
  margin: 0;
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
}

.toast-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
  margin-top: 4px;
}

.toast-btn {
  font-size: 12px;
  font-weight: 700;
  padding: 6px 12px;
  border-radius: 8px;
  text-decoration: none;
  display: inline-flex;
  align-items: center;
  gap: 4px;
}

.toast-btn-primary {
  background: var(--green);
  color: #fff;
}
.toast-btn-primary:hover {
  background: #2e714e;
}

.overlay{display:none}
@media(max-width:900px){
  .sidebar{width:240px;flex-basis:240px}
  .hero{grid-template-columns:1fr}
  .progress-metrics-grid{grid-template-columns:1fr}
  .progress-split-grid{grid-template-columns:1fr}
  .quick-grid{grid-template-columns:1fr}
}
@media(max-width:720px){
  .app{display:block}
  .sidebar{
    position:fixed;left:0;top:0;bottom:0;min-height:100vh;
    transform:translateX(-105%);box-shadow:20px 0 40px rgba(0,0,0,.16);
  }
  .sidebar.open{transform:translateX(0)}
  .overlay{
    position:fixed;inset:0;background:rgba(12,28,22,.42);z-index:15;
  }
  .overlay.show{display:block}
  .main{padding:17px 15px 35px}
  .menu-btn{display:grid;place-items:center}
  .topbar{align-items:center;margin-bottom:20px}
  .profile-name{display:none}
  .meal-plan-grid{grid-template-columns:1fr}
  .macro-row{grid-template-columns:1fr}
  .checkin-fields{grid-template-columns:1fr}
  .cards{grid-template-columns:1fr}
  .hero{padding:22px;border-radius:19px}
  .hero h2{font-size:29px}
  .hero-stat{display:none}
  .section-title{align-items:flex-start;flex-direction:column;gap:8px}
  .bottom-right-toast { right: 15px; left: 15px; width: auto; }
}
@media(max-width:420px){
  .actions .btn{width:100%}
  .welcome h1{font-size:25px}
}
</style>
</head>

<body>
<div class="app">
  <div class="overlay" id="overlay" aria-hidden="true"></div>

  <aside class="sidebar" id="sidebar" aria-label="Main navigation">
    <div class="brand">
      <div class="brand-icon">🥗</div>
      <div>
        <strong>AI Diet Planner</strong>
        <span>Personal nutrition assistant</span>
      </div>
    </div>

    <div class="nav-label">Menu</div>
    <nav class="nav">
      <a class="active" href="dashboard.php"><span class="nav-icon">⌂</span>Dashboard</a>
      <a href="generate_weekly.php"><span class="nav-icon">▦</span>Weekly Meal Plan</a>
      <a href="leaderboard.php"><span class="nav-icon">🏆</span>Leaderboard</a>
      <a href="user_inbox.php">
        <span class="nav-icon">📥</span>Inbox
        <?php if($unread_count > 0): ?>
          <span class="nav-badge"><?php echo $unread_count; ?></span>
        <?php endif; ?>
      </a>
      <a href="profile.php"><span class="nav-icon">👤</span>My Profile</a>
    </nav>

    <div class="sidebar-bottom">
      <a class="logout" href="javascript:void(0);" id="openLogoutBtn"><span class="nav-icon">↪</span>Logout</a>
    </div>
  </aside>

  <main class="main">
    <header class="topbar">
      <div class="topbar-left">
        <button class="menu-btn" id="menuBtn" type="button" aria-label="Open navigation" aria-expanded="false">☰</button>
        <div class="welcome">
          <div class="eyebrow">Your nutrition dashboard</div>
          <h1>Welcome, <?php echo htmlspecialchars($user['fullname']); ?> 👋</h1>
        </div>
      </div>
      <a class="profile" href="profile.php" title="View & Edit Profile">
        <div class="avatar">
          <?php echo htmlspecialchars(strtoupper(substr($user['fullname'], 0, 1))); ?>
        </div>
        <span class="profile-name"><?php echo htmlspecialchars($user['fullname']); ?></span>
      </a>
    </header>

    <section class="hero">
      <div>
        <div class="eyebrow">Smart meal planning</div>
        <h2>Eat better with a plan made around your goals.</h2>
        <p>Generate a weekly diet plan and use your nutritionist chat to make practical adjustments along the way.</p>
        <div class="actions">
          <a class="btn btn-primary" href="generate_weekly.php">🍽️ Generate Weekly Plan</a>
          <a class="btn btn-secondary" href="user_inbox.php">📥 View Inbox</a>
        </div>
      </div>
      
      <!-- RIVE INTERACTIVE MASCOT INTEGRATION -->
      <div class="hero-stat">
        <div class="mascot-container" id="mascotWrapper" title="Click or poke Kabi!">
          <canvas id="mascotCanvas" width="320" height="290"></canvas>
        </div>
        <span>Kabi - Your AI Nutrition Companion</span>
      </div>
    </section>

    <!-- PROGRESS MONITOR (TRACKER, PROOF/LEGITIMACY, CHECK-IN & HISTORY) -->
    <div class="section-title">
      <div>
        <h3>Progress Monitor</h3>
        <p>Track whether you are progressing toward your goal with adherence and result-legitimacy checks.</p>
      </div>
    </div>

    <?php if ($progressFlashSuccess !== ""): ?>
      <div class="progress-banner-alert success"><?php echo htmlspecialchars($progressFlashSuccess); ?></div>
    <?php endif; ?>
    <?php if ($progressFlashError !== ""): ?>
      <div class="progress-banner-alert error"><?php echo htmlspecialchars($progressFlashError); ?></div>
    <?php endif; ?>

    <section class="progress-monitor-card" id="progressMonitorSection">
      <div class="progress-top-bar">
        <div class="progress-badges-group">
          <span class="progress-status-pill <?php echo htmlspecialchars($progressSummary['tone']); ?>">
            <i class="fa-solid fa-chart-line"></i>
            <?php echo htmlspecialchars($progressSummary['status']); ?>
          </span>
          <span class="progress-status-pill <?php echo htmlspecialchars($legitimacySummary['badge_tone']); ?>">
            <i class="fa-solid fa-shield-check"></i>
            <?php echo htmlspecialchars($legitimacySummary['legitimacy_status']); ?>
          </span>
        </div>
        <span class="progress-goal-text">Goal: <?php echo htmlspecialchars($userGoalText); ?></span>
      </div>

      <div class="progress-metrics-grid">
        <div class="progress-metric-box">
          <small>Weight Trend</small>
          <strong>
            <?php if ($currentWeightVal !== null): ?>
              <?php echo htmlspecialchars(number_format($currentWeightVal, 1)); ?> kg
            <?php else: ?>
              N/A
            <?php endif; ?>
          </strong>
          <span>
            <?php if ($progressSummary['weight_delta'] !== null && $startWeightVal !== null): ?>
              <?php
                $delta = $progressSummary['weight_delta'];
                $deltaStr = ($delta > 0 ? '+' : '') . number_format($delta, 1) . ' kg';
              ?>
              Start: <?php echo htmlspecialchars(number_format($startWeightVal, 1)); ?> kg (<?php echo htmlspecialchars($deltaStr); ?>)
            <?php else: ?>
              Log weight to track delta
            <?php endif; ?>
          </span>
        </div>

        <div class="progress-metric-box">
          <small>Current BMI</small>
          <strong>
            <?php if ($currentBmiInfo): ?>
              <?php echo htmlspecialchars($currentBmiInfo['bmi']); ?>
            <?php else: ?>
              --
            <?php endif; ?>
          </strong>
          <span>
            <?php if ($currentBmiInfo): ?>
              <?php echo htmlspecialchars($currentBmiInfo['category']); ?> (<?php echo htmlspecialchars($currentHeightVal); ?> cm)
            <?php else: ?>
              Set height &amp; weight to compute BMI
            <?php endif; ?>
          </span>
        </div>

        <div class="progress-metric-box">
          <small>Meal Adherence</small>
          <strong><?php echo htmlspecialchars(number_format($adherenceInfo['adherence_pct'], 1)); ?>%</strong>
          <span>
            <?php echo (int)$adherenceInfo['completed_meals']; ?> of <?php echo (int)$adherenceInfo['total_meals']; ?> meals completed
          </span>
        </div>
      </div>

      <div class="progress-guidance-box">
        <strong>Guidance:</strong> <?php echo htmlspecialchars($progressSummary['guidance']); ?>
      </div>

      <div class="legitimacy-note-box <?php echo htmlspecialchars($legitimacySummary['badge_tone']); ?>">
        <strong>Result Legitimacy Check:</strong> <?php echo htmlspecialchars($legitimacySummary['reason']); ?>
      </div>

      <div class="progress-split-grid">
        <div class="checkin-form-box">
          <h4>Quick Progress Check-In &amp; Proof</h4>
          <form method="POST" action="dashboard.php#progressMonitorSection">
            <div class="checkin-fields">
              <div class="checkin-field">
                <label for="checkin_weight">Current Weight (kg)</label>
                <input type="number" step="0.1" min="20" max="400" id="checkin_weight" name="checkin_weight"
                       value="<?php echo $currentWeightVal !== null ? htmlspecialchars((string)$currentWeightVal) : ''; ?>" required>
              </div>
              <div class="checkin-field">
                <label for="checkin_height">Height (cm, optional)</label>
                <input type="number" step="0.1" min="50" max="260" id="checkin_height" name="checkin_height"
                       value="<?php echo $currentHeightVal !== null ? htmlspecialchars((string)$currentHeightVal) : ''; ?>">
              </div>
              <div class="checkin-field full">
                <label for="checkin_notes">Proof / Check-In Note (recommended)</label>
                <input type="text" id="checkin_notes" name="checkin_notes" maxlength="180" placeholder="e.g., Followed meal plan all week, weighed in morning">
              </div>
            </div>
            <button type="submit" name="log_progress_checkin" class="btn btn-primary">Save Check-In</button>
          </form>
        </div>

        <div class="history-log-box">
          <h4>Progress &amp; Proof History</h4>
          <?php if (!empty($historyEntries)): ?>
            <div class="history-table-wrap">
              <table class="history-table">
                <thead>
                  <tr>
                    <th>Date</th>
                    <th>Weight</th>
                    <th>Proof</th>
                    <th>Check</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($historyEntries as $hEntry): ?>
                    <tr>
                      <td><?php echo htmlspecialchars($hEntry['date_label']); ?></td>
                      <td>
                        <?php echo htmlspecialchars(number_format((float)$hEntry['weight'], 1)); ?> kg
                        <?php if ($hEntry['bmi'] !== null): ?>
                          <br><span>BMI <?php echo htmlspecialchars($hEntry['bmi']); ?></span>
                        <?php endif; ?>
                      </td>
                      <td>
                        <?php if ($hEntry['notes'] !== ''): ?>
                          <span class="mini-flag good">Note</span><br>
                          <span><?php echo htmlspecialchars($hEntry['notes']); ?></span>
                        <?php else: ?>
                          <span class="mini-flag steady">No Note</span>
                        <?php endif; ?>
                      </td>
                      <td>
                        <span class="mini-flag <?php echo htmlspecialchars($hEntry['legitimacy_tone'] ?? 'steady'); ?>">
                          <?php echo htmlspecialchars($hEntry['legitimacy_label'] ?? 'Logged'); ?>
                        </span>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php else: ?>
            <p class="meal-empty-sub">No check-in history yet. Submit a check-in on the left to start tracking.</p>
          <?php endif; ?>
        </div>
      </div>
    </section>

    <!-- LATEST ADDED MEAL PLANS (3 PER VIEW WITH LEFT/RIGHT BUTTONS & LIVE SYNC) -->
    <div class="section-title">
      <div>
        <h3>Latest Meal Plans</h3>
        <p>Automatically updates when an admin or nutritionist adds a new meal plan.</p>
      </div>
      <div class="meal-controls">
        <span class="live-pill"><span class="live-dot"></span>Live Sync</span>
        <div class="carousel-nav-group <?php echo count($latest_meals) > 3 ? '' : 'is-hidden'; ?>" id="mealCarouselNav">
          <button type="button" class="carousel-btn" id="prevMealsBtn" data-slide-dir="-1" aria-label="Previous meal plans">
            <i class="fa-solid fa-chevron-left"></i>
          </button>
          <span class="carousel-page-info" id="mealPageInfo">1 / <?php echo $totalMealPages; ?></span>
          <button type="button" class="carousel-btn" id="nextMealsBtn" data-slide-dir="1" aria-label="Next meal plans">
            <i class="fa-solid fa-chevron-right"></i>
          </button>
        </div>
      </div>
    </div>

    <section class="meal-plan-grid" id="latestMealPlansGrid">
      <?php if (!empty($latest_meals)): ?>
        <?php foreach (array_slice($latest_meals, 0, 3) as $idx => $meal): ?>
          <article class="meal-plan-card" data-meal-id="<?php echo (int)$meal['id']; ?>">
            <div class="meal-plan-thumb">
              <img class="meal-thumb-img" src="<?php echo htmlspecialchars($meal['image']); ?>" alt="<?php echo htmlspecialchars($meal['title']); ?>">
            </div>
            <div class="meal-plan-body">
              <span class="meal-goal-badge"><?php echo htmlspecialchars($meal['goal']); ?></span>
              <h4 class="meal-plan-title"><?php echo htmlspecialchars($meal['title']); ?></h4>
              <p class="meal-plan-desc"><?php echo htmlspecialchars($meal['description']); ?></p>
              <div class="meal-plan-kcal">🔥 <?php echo number_format((int)$meal['calories']); ?> kcal/day</div>
              <button type="button" class="btn-view-plan" data-meal-idx="<?php echo (int)$idx; ?>">
                View Plan
              </button>
            </div>
          </article>
        <?php endforeach; ?>
      <?php else: ?>
        <div class="meal-empty-box">
          <p class="meal-empty-title">No meal plans added yet.</p>
          <p class="meal-empty-sub">New meal plans added by an admin or nutritionist will appear here automatically.</p>
        </div>
      <?php endif; ?>
    </section>

    <div class="section-title">
      <div>
        <h3>Get started</h3>
        <p>Choose what you want to do next.</p>
      </div>
    </div>

    <section class="cards">
      <article class="card">
        <div class="card-top">
          <div class="card-icon">🍱</div>
        </div>
        <h3>Your AI Meal Plan</h3>
        <p>Generate a weekly Artificial Intelligence based diet plan tailored to your goals and make meal planning easier.</p>
        <a class="btn btn-primary" href="generate_weekly.php">Generate Plan <span>→</span></a>
      </article>

      <article class="card">
        <div class="card-top">
          <div class="card-icon">📥</div>
        </div>
        <h3>Messages Inbox</h3>
        <p>Check your messages and conversations with nutritionists to discuss your diet plans and guidance.</p>
        <a class="btn btn-secondary" href="user_inbox.php">Open Inbox <span>→</span></a>
      </article>
    </section>

    <div class="section-title">
      <div>
        <h3>Quick navigation</h3>
        <p>Everything you need is one tap away.</p>
      </div>
    </div>

    <section class="quick-grid">
      <a class="quick" href="generate_weekly.php">
        <b>📅 Weekly Meal Plan</b>
        <span>Create your next 7-day meal plan.</span>
      </a>
      <a class="quick" href="user_inbox.php">
        <b>📥 Messages Inbox</b>
        <span>View all nutritionist conversations.</span>
      </a>
      <a class="quick" href="profile.php">
        <b>👤 Edit Profile</b>
        <span>Update preferences &amp; body metrics.</span>
      </a>
    </section>
  </main>

  <!-- LOWER RIGHT NOTIFICATION BAR / TOAST -->
  <?php if ($latest_message && $unread_count > 0): ?>
  <div id="notificationToast" class="bottom-right-toast">
    <div class="toast-header">
      <div class="toast-title-group">
        <div class="toast-icon">💬</div>
        <strong>New Nutritionist Message</strong>
      </div>
      <button type="button" class="toast-close" id="closeToastBtn" aria-label="Close notification">&times;</button>
    </div>
    <p class="toast-body">
      <b><?php echo htmlspecialchars($latest_message['sender_name'] ?? 'Nutritionist'); ?>:</b> 
      <?php echo htmlspecialchars($latest_message['message'] ?? 'Sent you a message regarding your diet plan.'); ?>
    </p>
    <div class="toast-footer">
      <a href="user_inbox.php" class="toast-btn toast-btn-primary">Open Inbox →</a>
    </div>
  </div>
  <?php endif; ?>
</div>

<!-- VIEW PLAN MODAL -->
<div id="viewPlanModal" class="plan-modal-overlay" role="dialog" aria-modal="true" aria-labelledby="planModalTitle">
  <div class="plan-modal-card">
    <div class="plan-modal-hero">
      <img id="planModalImg" src="" alt="Meal Plan Preview">
      <button type="button" class="plan-modal-close" id="closePlanModalBtn" aria-label="Close modal">&times;</button>
    </div>
    <div class="plan-modal-body">
      <span id="planModalGoal" class="meal-goal-badge"></span>
      <h3 id="planModalTitle" class="plan-modal-title"></h3>
      <div id="planModalKcal" class="plan-modal-kcal"></div>

      <div class="macro-row">
        <div class="macro-box">
          <span>🌾 Carbs</span>
          <strong id="planModalCarbs">0g</strong>
        </div>
        <div class="macro-box">
          <span>🥑 Fats</span>
          <strong id="planModalFats">0g</strong>
        </div>
      </div>

      <p id="planModalDesc" class="plan-modal-desc"></p>

      <div class="instructions-box">
        <div class="instructions-header">
          <span>👨‍🍳 Cooking Instructions</span>
          <span id="planInstructionsTag" class="instructions-tag">Shared Guide</span>
        </div>
        <p id="planModalInstructions" class="instructions-content">Loading instructions...</p>
      </div>

      <div class="plan-modal-actions">
        <button type="button" class="btn btn-secondary" id="footerClosePlanModalBtn">Close</button>
      </div>
    </div>
  </div>
</div>

<!-- LOGOUT CONFIRMATION MODAL -->
<div id="logoutModal" class="logout-modal-overlay">
  <div class="logout-modal-card">
    <div class="logout-modal-icon">🚪</div>
    <h3>Confirm Logout</h3>
    <p>Are you sure you want to log out of your session?</p>
    <div class="logout-modal-actions">
      <button type="button" class="btn-modal-cancel" id="cancelLogoutBtn">Cancel</button>
      <a href="../auth/logout.php" class="btn-modal-logout">Yes, Logout</a>
    </div>
  </div>
</div>

<!-- RIVE RUNTIME SCRIPT LIBRARY -->
<script src="https://unpkg.com/@rive-app/canvas@latest" nonce="<?= htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') ?>"></script>

<script nonce="<?= htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') ?>">
if (typeof rive !== 'undefined' && rive.suppressDeprecationWarnings) {
  rive.suppressDeprecationWarnings = ["state-machines-param", "state-machine-inputs"];
}

let mascotRive = null;
let mascotInputs = {};
const FALLBACK_MEAL_IMG = 'https://images.unsplash.com/photo-1546069901-ba9599a7e63c?auto=format&fit=crop&w=800&q=80';
let currentTopMealId = <?php echo !empty($latest_meals) ? (int)$latest_meals[0]['id'] : 0; ?>;
let currentMealsSnapshot = <?php echo json_encode($latest_meals); ?>;
let mealSlideStart = 0;
let activeModalRequestToken = 0;

function getCardsPerView() {
  return window.innerWidth <= 720 ? 1 : 3;
}

function escapeHtml(str) {
  return String(str ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;');
}

function formatPlainInstructions(text) {
  return String(text ?? '')
    .replace(/\*\*/g, '')
    .trim();
}

function attachMealImageFallbacks(root = document) {
  root.querySelectorAll('img.meal-thumb-img').forEach((img) => {
    if (!img.dataset.fallbackBound) {
      img.dataset.fallbackBound = '1';
      img.addEventListener('error', function() {
        if (this.src !== FALLBACK_MEAL_IMG) {
          this.src = FALLBACK_MEAL_IMG;
        }
      });
    }
  });
}

function updateCarouselControls() {
  const navEl = document.getElementById('mealCarouselNav');
  const prevBtn = document.getElementById('prevMealsBtn');
  const nextBtn = document.getElementById('nextMealsBtn');
  const pageInfo = document.getElementById('mealPageInfo');
  if (!navEl || !prevBtn || !nextBtn || !pageInfo) return;

  const perView = getCardsPerView();
  const total = currentMealsSnapshot.length;

  if (total <= perView) {
    navEl.classList.add('is-hidden');
    return;
  }

  navEl.classList.remove('is-hidden');
  const maxStart = Math.max(0, total - perView);
  if (mealSlideStart > maxStart) {
    mealSlideStart = maxStart;
  }

  const totalPages = Math.ceil(total / perView);
  const currentPage = Math.min(totalPages, Math.floor(mealSlideStart / perView) + 1);

  prevBtn.disabled = mealSlideStart <= 0;
  nextBtn.disabled = mealSlideStart >= maxStart;
  pageInfo.textContent = `${currentPage} / ${totalPages}`;
}

function slideMealPlans(direction) {
  const perView = getCardsPerView();
  const total = currentMealsSnapshot.length;
  const maxStart = Math.max(0, total - perView);
  mealSlideStart = Math.min(maxStart, Math.max(0, mealSlideStart + direction * perView));
  renderMealPlansGrid(currentMealsSnapshot);
}

function renderMealPlansGrid(meals) {
  const grid = document.getElementById('latestMealPlansGrid');
  if (!grid) return;

  if (!Array.isArray(meals) || meals.length === 0) {
    mealSlideStart = 0;
    updateCarouselControls();
    grid.innerHTML = `
      <div class="meal-empty-box">
        <p class="meal-empty-title">No meal plans added yet.</p>
        <p class="meal-empty-sub">New meal plans added by an admin or nutritionist will appear here automatically.</p>
      </div>
    `;
    return;
  }

  const perView = getCardsPerView();
  const maxStart = Math.max(0, meals.length - perView);
  if (mealSlideStart > maxStart) {
    mealSlideStart = maxStart;
  }

  const sliceEnd = Math.min(meals.length, mealSlideStart + perView);
  const visibleItems = [];
  for (let i = mealSlideStart; i < sliceEnd; i++) {
    visibleItems.push({ meal: meals[i], idx: i });
  }

  grid.innerHTML = visibleItems.map(({ meal, idx }) => {
    const safeImg = escapeHtml(meal.image || FALLBACK_MEAL_IMG);
    const safeTitle = escapeHtml(meal.title || 'Meal Plan');
    const safeGoal = escapeHtml(meal.goal || 'General Wellness');
    const safeDesc = escapeHtml(meal.description || 'Personalized nutrition plan tailored to your daily goals.');
    const kcalFormatted = Number(meal.calories || 350).toLocaleString();
    return `
      <article class="meal-plan-card" data-meal-id="${Number(meal.id || 0)}">
        <div class="meal-plan-thumb">
          <img class="meal-thumb-img" src="${safeImg}" alt="${safeTitle}">
        </div>
        <div class="meal-plan-body">
          <span class="meal-goal-badge">${safeGoal}</span>
          <h4 class="meal-plan-title">${safeTitle}</h4>
          <p class="meal-plan-desc">${safeDesc}</p>
          <div class="meal-plan-kcal">🔥 ${kcalFormatted} kcal/day</div>
          <button type="button" class="btn-view-plan" data-meal-idx="${idx}">
            View Plan
          </button>
        </div>
      </article>
    `;
  }).join('');

  attachMealImageFallbacks(grid);
  updateCarouselControls();
}

function openMealPlanByIndex(idx) {
  const meal = currentMealsSnapshot[idx];
  if (meal) {
    openMealPlanModal(meal, idx);
  }
}

async function openMealPlanModal(meal, snapshotIdx = -1) {
  const modal = document.getElementById('viewPlanModal');
  if (!modal || !meal) return;

  const requestToken = ++activeModalRequestToken;
  const imgEl = document.getElementById('planModalImg');
  const goalEl = document.getElementById('planModalGoal');
  const titleEl = document.getElementById('planModalTitle');
  const kcalEl = document.getElementById('planModalKcal');
  const carbsEl = document.getElementById('planModalCarbs');
  const fatsEl = document.getElementById('planModalFats');
  const descEl = document.getElementById('planModalDesc');
  const instEl = document.getElementById('planModalInstructions');
  const tagEl = document.getElementById('planInstructionsTag');

  imgEl.src = meal.image || FALLBACK_MEAL_IMG;
  imgEl.onerror = function() {
    if (this.src !== FALLBACK_MEAL_IMG) {
      this.src = FALLBACK_MEAL_IMG;
    }
  };
  imgEl.alt = meal.title || 'Meal Plan';

  goalEl.textContent = meal.goal || 'General Wellness';
  titleEl.textContent = meal.title || 'Meal Plan';
  kcalEl.textContent = `🔥 ${Number(meal.calories || 350).toLocaleString()} kcal/day`;
  carbsEl.textContent = `${Number(meal.carbs || 0)}g`;
  fatsEl.textContent = `${Number(meal.fats || 0)}g`;
  descEl.textContent = meal.description || 'Nutrition plan tailored for your daily goals.';

  modal.classList.add('active');

  if (meal.instructions && String(meal.instructions).trim() !== '') {
    instEl.textContent = formatPlainInstructions(meal.instructions);
    tagEl.textContent = 'Shared Guide';
    return;
  }

  instEl.textContent = 'Generating shared cooking instructions...';
  tagEl.textContent = 'AI Assistant';

  try {
    const formData = new URLSearchParams();
    formData.append('meal_id', String(meal.id || 0));
    formData.append('title', String(meal.title || 'Meal Plan'));
    formData.append('goal', String(meal.goal || 'General Wellness'));
    formData.append('calories', String(meal.calories || 350));
    formData.append('carbs', String(meal.carbs || 0));
    formData.append('fats', String(meal.fats || 0));
    formData.append('description', String(meal.description || ''));
    formData.append('existing_instructions', String(meal.instructions || ''));

    const res = await fetch('dashboard.php?action=ai_instructions', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: formData.toString()
    });
    const data = await res.json();
    if (requestToken !== activeModalRequestToken) return;

    if (data && data.ok && data.instructions) {
      const cleanedInst = formatPlainInstructions(data.instructions);
      instEl.textContent = cleanedInst;
      tagEl.textContent = data.cached ? 'Shared Guide' : 'Saved for All Users';
      meal.instructions = cleanedInst;
      if (snapshotIdx >= 0 && currentMealsSnapshot[snapshotIdx]) {
        currentMealsSnapshot[snapshotIdx].instructions = cleanedInst;
      }
    } else {
      instEl.textContent = '1. Prepare fresh ingredients.\n2. Cook evenly until done and serve warm.';
      tagEl.textContent = 'Guide';
    }
  } catch (err) {
    if (requestToken === activeModalRequestToken) {
      instEl.textContent = '1. Prepare fresh ingredients.\n2. Cook evenly until done and serve warm.';
      tagEl.textContent = 'Guide';
    }
  }
}

function closeMealPlanModal() {
  activeModalRequestToken++;
  const modal = document.getElementById('viewPlanModal');
  if (modal) modal.classList.remove('active');
}

async function syncLatestMealPlans() {
  try {
    const res = await fetch('dashboard.php?action=latest_meals', { cache: 'no-store' });
    if (!res.ok) return;
    const data = await res.json();
    if (!data || !data.ok || !Array.isArray(data.meals)) return;

    const newSignature = JSON.stringify(data.meals);
    const oldSignature = JSON.stringify(currentMealsSnapshot);
    if (newSignature !== oldSignature) {
      const hadNewTopMeal = (data.top_id || 0) !== currentTopMealId;
      currentMealsSnapshot = data.meals;
      currentTopMealId = data.top_id || 0;
      if (hadNewTopMeal) {
        mealSlideStart = 0;
      }
      renderMealPlansGrid(data.meals);
    }
  } catch (e) {
    // Silent retry on next poll interval
  }
}

window.addEventListener('DOMContentLoaded', () => {
  attachMealImageFallbacks(document);
  updateCarouselControls();

  document.querySelectorAll('[data-slide-dir]').forEach((btn) => {
    btn.addEventListener('click', () => {
      slideMealPlans(parseInt(btn.getAttribute('data-slide-dir'), 10) || 0);
    });
  });

  document.getElementById('latestMealPlansGrid')?.addEventListener('click', (e) => {
    const viewBtn = e.target.closest('.btn-view-plan');
    if (viewBtn) {
      const idx = parseInt(viewBtn.getAttribute('data-meal-idx'), 10);
      if (!Number.isNaN(idx)) {
        openMealPlanByIndex(idx);
      }
    }
  });

  document.getElementById('closePlanModalBtn')?.addEventListener('click', closeMealPlanModal);
  document.getElementById('footerClosePlanModalBtn')?.addEventListener('click', closeMealPlanModal);
  document.getElementById('openLogoutBtn')?.addEventListener('click', showLogoutModal);
  document.getElementById('cancelLogoutBtn')?.addEventListener('click', closeLogoutModal);
  document.getElementById('closeToastBtn')?.addEventListener('click', closeToast);

  setInterval(syncLatestMealPlans, 6000);
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) syncLatestMealPlans();
  });

  window.addEventListener('resize', () => {
    renderMealPlansGrid(currentMealsSnapshot);
  });

  const planModal = document.getElementById('viewPlanModal');
  if (planModal) {
    planModal.addEventListener('click', function(e) {
      if (e.target === this) closeMealPlanModal();
    });
  }

  try {
    mascotRive = new rive.Rive({
      src: "../assets/rive/uploads/kabi.riv",
      canvas: document.getElementById("mascotCanvas"),
      stateMachine: "Kabi",
      autoplay: true,
      onLoad: () => {
        mascotRive.resizeDrawingSurfaceToCanvas();
        
        try {
          const inputs = mascotRive.stateMachineInputs("Kabi");
          if (inputs && inputs.length > 0) {
            inputs.forEach(input => {
              mascotInputs[input.name] = input;
            });
            
            const fullExerciseSequence = [
              { pose: 1, delay: 0 },
              { pose: 0, delay: 4000 },
              { pose: 2, delay: 8000 },
              { pose: 0, delay: 12000 },
              { pose: 4, delay: 16000 },
              { pose: 0, delay: 20000 },
              { pose: 7, delay: 24000 },
              { pose: 0, delay: 28000 },
              { pose: 25, delay: 32000 },
              { pose: 0, delay: 36000 },
              { pose: 27, delay: 40000 },
              { pose: 0, delay: 44000 },
              { pose: 19, delay: 48000 },
              { pose: 0, delay: 52000 }
            ];

            fullExerciseSequence.forEach(step => {
              setTimeout(() => {
                if (mascotInputs['pose']) {
                  mascotInputs['pose'].value = step.pose;
                  if (step.pose !== 0 && mascotInputs['mood']) {
                    mascotInputs['mood'].value = 1;
                  }
                }
              }, step.delay);
            });
          }
        } catch (e) {
          // Ignore state machine input errors if absent
        }
      }
    });

    const canvasEl = document.getElementById("mascotCanvas");
    
    canvasEl?.addEventListener('pointermove', (e) => {
      if (mascotRive) mascotRive.pointerMove(e);
    });

    canvasEl?.addEventListener('pointerdown', (e) => {
      if (mascotRive) mascotRive.pointerDown(e);
    });

    canvasEl?.addEventListener('pointerup', (e) => {
      if (mascotRive) mascotRive.pointerUp(e);
    });

    const wrapper = document.getElementById("mascotWrapper");
    wrapper?.addEventListener('click', () => {
      if (mascotInputs['poke']) {
        mascotInputs['poke'].fire();
      } else if (mascotInputs['pose']) {
        const funPoses = [7, 2, 25, 27, 4, 19];
        const randomPose = funPoses[Math.floor(Math.random() * funPoses.length)];
        
        mascotInputs['pose'].value = randomPose;
        if (mascotInputs['mood']) mascotInputs['mood'].value = 1;

        setTimeout(() => {
          if (mascotInputs['pose']) {
            mascotInputs['pose'].value = 0;
          }
        }, 1800);
      }
    });

  } catch (err) {
    // Ignore Rive initialization errors
  }
});

document.addEventListener('keydown', function(e) {
  if (e.key === 'Escape') {
    closeMealPlanModal();
    closeLogoutModal();
  }
});

function closeToast() {
  const toast = document.getElementById('notificationToast');
  if (toast) {
    toast.classList.add('closing');
    setTimeout(() => toast.remove(), 200);
  }
}

function showLogoutModal() {
  document.getElementById('logoutModal').classList.add('active');
}

function closeLogoutModal() {
  document.getElementById('logoutModal').classList.remove('active');
}

document.getElementById('logoutModal')?.addEventListener('click', function(e) {
  if (e.target === this) {
    closeLogoutModal();
  }
});

(function(){
  const sidebar = document.getElementById('sidebar');
  const overlay = document.getElementById('overlay');
  const menuBtn = document.getElementById('menuBtn');

  function setMenu(open){
    sidebar.classList.toggle('open', open);
    overlay.classList.toggle('show', open);
    menuBtn.setAttribute('aria-expanded', String(open));
    overlay.setAttribute('aria-hidden', String(!open));
  }

  menuBtn?.addEventListener('click', function(){
    setMenu(!sidebar.classList.contains('open'));
  });

  overlay?.addEventListener('click', function(){ setMenu(false); });

  sidebar.querySelectorAll('a').forEach(function(link){
    link.addEventListener('click', function(){
      if(window.innerWidth <= 720) setMenu(false);
    });
  });

  window.addEventListener('resize', function(){
    if(window.innerWidth > 720) setMenu(false);
  });
})();
</script>
</body>
</html>