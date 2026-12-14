<?php
/**
 * AI-Based Diet and Nutritional Planner System
 */

// Prevent browser caching
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

session_start();
date_default_timezone_set('Asia/Manila');
require_once '../config.php';
require_once __DIR__ . '/usda_foundation_verifier.php';

$nonce = $csp_nonce ?? (defined('CSP_NONCE') ? CSP_NONCE : base64_encode(random_bytes(16)));
$usdaVerifier = new UsdaFoundationVerifier($conn);

// Redirect kung ang user ay hindi naka-login
if (!isset($_SESSION['user_id'])) {
    header("Location: ../auth/login.php");
    exit;
}

$user_id = $_SESSION['user_id'];

function getUserTableColumns($conn): array {
    try {
        $stmt = $conn->prepare("SELECT column_name FROM information_schema.columns WHERE table_schema = CURRENT_SCHEMA() AND table_name = 'users'");
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
    } catch (Exception $e) {
        return [];
    }
}

function normalizeGoalCode($rawGoal): string {
    $g = strtolower(trim((string)$rawGoal));
    if (strpos($g, 'lose') !== false || strpos($g, 'loss') !== false) {
        return 'lose';
    }
    if (strpos($g, 'gain') !== false || strpos($g, 'muscle') !== false) {
        return 'gain';
    }
    return 'maintain';
}

function formatGoalDisplay($goalCode): string {
    $code = normalizeGoalCode($goalCode);
    if ($code === 'lose') return 'Lose Weight';
    if ($code === 'gain') return 'Gain Weight';
    return 'Maintain Weight';
}

function computeBmiProfile($heightCm, $weightKg, int $age = 25) {
    $h = (float)$heightCm;
    $w = (float)$weightKg;
    if ($h <= 0 || $w <= 0) {
        return [
            'has_metrics' => false,
            'bmi' => null,
            'bmi_display' => 'N/A',
            'category' => 'Normal Weight',
            'badge_class' => 'bmi-neutral',
            'recommended_code' => 'maintain',
            'recommended_goal' => 'Maintain Weight',
            'note' => 'Set height and weight in My Profile for BMI-based goal calculation.'
        ];
    }

    $heightM = $h / 100.0;
    $bmi = round($w / ($heightM * $heightM), 1);
    $upperNormal = ($age >= 60) ? 27.0 : 25.0;

    if ($bmi < 18.5) {
        return [
            'has_metrics' => true,
            'bmi' => $bmi,
            'bmi_display' => number_format($bmi, 1, '.', ''),
            'category' => 'Underweight',
            'badge_class' => 'bmi-warn',
            'recommended_code' => 'gain',
            'recommended_goal' => 'Gain Weight',
            'note' => 'BMI < 18.5 (Underweight): Goal automatically set to Gain Weight.'
        ];
    } elseif ($bmi < $upperNormal) {
        return [
            'has_metrics' => true,
            'bmi' => $bmi,
            'bmi_display' => number_format($bmi, 1, '.', ''),
            'category' => 'Normal Weight',
            'badge_class' => 'bmi-good',
            'recommended_code' => 'maintain',
            'recommended_goal' => 'Maintain Weight',
            'note' => 'BMI within healthy range: Goal automatically set to Maintain Weight.'
        ];
    } elseif ($bmi < 30.0) {
        return [
            'has_metrics' => true,
            'bmi' => $bmi,
            'bmi_display' => number_format($bmi, 1, '.', ''),
            'category' => 'Overweight',
            'badge_class' => 'bmi-warn',
            'recommended_code' => 'lose',
            'recommended_goal' => 'Lose Weight',
            'note' => 'BMI 25.0–29.9 (Overweight): Goal automatically set to Lose Weight.'
        ];
    } else {
        return [
            'has_metrics' => true,
            'bmi' => $bmi,
            'bmi_display' => number_format($bmi, 1, '.', ''),
            'category' => 'Obese',
            'badge_class' => 'bmi-alert',
            'recommended_code' => 'lose',
            'recommended_goal' => 'Lose Weight',
            'note' => 'BMI >= 30.0 (Obese): Goal automatically set to Lose Weight.'
        ];
    }
}

/* =========================================================
   OPENAI AI CLASS (Meal, Alternatives & Cooking Instructions)
========================================================= */
class NutriAI {
    private $apiKey;
    private $chatApiUrl = "https://api.openai.com/v1/chat/completions";

    public function __construct() {
        $this->apiKey = getenv('OPENAI_API_KEY');
    }

    public function generateMealPlan($formData) {
        $cleanKey = trim($this->apiKey);
        if (empty($cleanKey)) throw new Exception("API Key is missing.");

        $numDays = isset($formData['num_days']) ? (int)$formData['num_days'] : 7;
        
        $allergies = trim($formData['allergies'] ?? 'None');
        if (empty($allergies) || strtolower($allergies) === 'none') {
            $allergies = 'None';
            $allergyContext = "";
        } else {
            $allergyContext = "CRITICAL ALLERGIES WARNING: The user is strictly allergic to [ {$allergies} ]. YOU MUST ABSOLUTELY EXCLUDE these ingredients or any derivatives from all meals across all days.";
        }

        $activityLevel = $formData['activityLevel'] ?? 'Moderate';
        $goal = $formData['goal'] ?? 'Maintain Weight';
        $dietType = $formData['dietType'] ?? 'Balanced';
        $bmiVal = $formData['bmi'] ?? 'N/A';
        $bmiCat = $formData['bmi_category'] ?? 'Normal Weight';

        $systemPrompt = "You are a professional Nutritionist AI. Generate a complete {$numDays}-DAY meal plan. Return ONLY a valid JSON object. $allergyContext "
                      . "Structure: { \"summary\": { \"total_avg_calories\": number, \"primary_focus\": string }, "
                      . "\"days\": [ { \"day_number\": number, \"meals\": [ { \"type\": \"Breakfast|Lunch|Dinner|Snack\", \"name\": \"string with specific portion\", "
                      . "\"calories\": number, \"protein\": \"string\", \"carbs\": \"string\", \"fats\": \"string\", "
                      . "\"ingredients\": [\"string with exact quantity\"], "
                      . "\"ingredient_items\": [ { \"name\": \"basic food ingredient name e.g. chicken breast, oats, egg, broccoli, banana\", \"grams\": number, \"display\": \"150g chicken breast\" } ], "
                      . "\"instructions\": [\"Step 1 clear cooking/preparation instruction\", \"Step 2...\"] } ] } ] } "
                      . "CRITICAL: Make sure 'day_number' increments sequentially from 1 up to {$numDays} without repeating day numbers. Use simple, standard basic food nouns in 'ingredient_items.name' so they match USDA Foundation foods, and write clear step-by-step cooking instructions using those ingredients.";

        $userQuery = "User: {$formData['age']}yo, {$formData['weight']}kg, {$formData['height']}cm, BMI {$bmiVal} ({$bmiCat}). Goal: {$goal}. Diet: {$dietType}. Activity: {$activityLevel}. Allergies: {$allergies}. Generate for exactly {$numDays} days with unique and correct day numbers, clean USDA-friendly ingredient names, and accurate cooking steps.";

        $result = $this->fetchFromChat($systemPrompt, $userQuery, $cleanKey);

        if ($result && isset($result['days']) && is_array($result['days'])) {
            foreach ($result['days'] as $index => &$day) {
                $day['day_number'] = $index + 1;
            }
            unset($day);
        }

        return $result;
    }

    public function getAlternativeMeals($mealType, $targetCalories, $diet, $allergies) {
        $cleanKey = trim($this->apiKey);
        $allergyContext = (!empty($allergies) && strtolower($allergies) !== 'none') ? "CRITICAL ALLERGIES: $allergies. STRICTLY EXCLUDE THESE." : "";

        $systemPrompt = "You are a Nutritionist AI. The user wants to REGENERATE A MEAL and needs 3 DIFFERENT OPTIONS. Return ONLY a valid JSON object. $allergyContext "
                      . "Structure: { \"alternatives\": [ { \"type\": \"$mealType\", \"name\": \"string with portion\", \"calories\": number, \"protein\": \"string\", \"carbs\": \"string\", \"fats\": \"string\", "
                      . "\"ingredients\": [\"string with quantity\"], "
                      . "\"ingredient_items\": [ { \"name\": \"basic food ingredient name\", \"grams\": number, \"display\": \"150g ingredient\" } ], "
                      . "\"instructions\": [\"Step 1 clear cooking/preparation instruction\", \"Step 2...\"] } ] }";
        
        $userQuery = "Generate 3 different $mealType alternatives. Target calories: around $targetCalories. Diet type: $diet. Use clean basic food ingredient names for USDA Foundation matching and include clear step-by-step cooking instructions for each.";

        return $this->fetchFromChat($systemPrompt, $userQuery, $cleanKey);
    }

    public function generateCookingInstructions($mealName, $ingredients = []) {
        if (!isset($_SESSION['meal_instruction_cache']) || !is_array($_SESSION['meal_instruction_cache'])) {
            $_SESSION['meal_instruction_cache'] = [];
        }

        $cacheKey = md5(strtolower(trim($mealName)) . '|' . json_encode($ingredients));
        if (!empty($_SESSION['meal_instruction_cache'][$cacheKey])) {
            return $_SESSION['meal_instruction_cache'][$cacheKey];
        }

        $cleanKey = trim($this->apiKey);
        $ingList = !empty($ingredients) ? implode(', ', $ingredients) : 'standard ingredients for this dish';

        if (!empty($cleanKey)) {
            $systemPrompt = "You are a helpful culinary and nutrition assistant. Provide concise, accurate, step-by-step cooking or preparation instructions using ONLY the provided verified ingredients and portions. Return ONLY a valid JSON object: { \"instructions\": [\"string\", \"string\"] } without numbering prefixes inside the strings.";
            $userQuery = "Meal: {$mealName}. Verified Ingredients: {$ingList}. Give 4 to 6 clear step-by-step cooking/preparation instructions based on these exact ingredients.";

            $res = $this->fetchFromChat($systemPrompt, $userQuery, $cleanKey, 2, 1);
            if (!empty($res['instructions']) && is_array($res['instructions'])) {
                $_SESSION['meal_instruction_cache'][$cacheKey] = $res['instructions'];
                return $res['instructions'];
            }
        }

        $fallbackSteps = [
            "Prepare and measure the verified ingredients: {$ingList}.",
            "Wash, chop, or prep the ingredients cleanly for {$mealName}.",
            "Cook over medium heat using healthy cooking methods (grilling, steaming, boiling, or light pan-searing) until done.",
            "Plate {$mealName} according to your portion size and serve warm."
        ];
        $_SESSION['meal_instruction_cache'][$cacheKey] = $fallbackSteps;
        return $fallbackSteps;
    }

    private function fetchFromChat($systemPrompt, $userQuery, $key, $retries = 3, $backoff = 2) {
        $payload = [
            "model" => "gpt-4o-mini",
            "messages" => [
                ["role" => "system", "content" => $systemPrompt],
                ["role" => "user", "content" => $userQuery]
            ],
            "response_format" => ["type" => "json_object"],
            "temperature" => 0.8 
        ];

        $ch = curl_init($this->chatApiUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json', 'Authorization: Bearer ' . $key]);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_TIMEOUT, 90); 
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode === 200) {
            $data = json_decode($response, true);
            $jsonStr = $data['choices'][0]['message']['content'] ?? null;
            if ($jsonStr) return json_decode(trim(str_replace(['```json', '```'], '', $jsonStr)), true);
        }

        if ($retries > 0 && ($httpCode === 429 || $httpCode >= 500)) {
            sleep($backoff);
            return $this->fetchFromChat($systemPrompt, $userQuery, $key, $retries - 1, $backoff * 2);
        }
        return null;
    }
}

/* =========================================================
   HELPER: EXTRACT VERIFIED INGREDIENT LABELS FOR INSTRUCTIONS
========================================================= */
function extractVerifiedIngredientList(array $meal): array {
    $list = [];
    if (!empty($meal['usda_matched_details']) && is_array($meal['usda_matched_details'])) {
        foreach ($meal['usda_matched_details'] as $md) {
            $label = trim((string)($md['ingredient'] ?? ''));
            if ($label !== '') {
                $list[] = $label;
            }
        }
    }
    if (empty($list) && !empty($meal['ingredients']) && is_array($meal['ingredients'])) {
        foreach ($meal['ingredients'] as $ing) {
            $s = trim((string)$ing);
            if ($s !== '') $list[] = $s;
        }
    }
    return array_values(array_unique($list));
}

/* =========================================================
   AJAX HANDLERS
========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');
    
    try {
        $planner = new NutriAI();
        
        if ($_POST['action'] === 'get_alternatives') {
            $result = $planner->getAlternativeMeals($_POST['meal_type'], (int)$_POST['calories'], $_POST['diet_type'] ?? 'None', $_POST['allergies'] ?? 'None');
            $alts = $result['alternatives'] ?? [];
            if (is_array($alts)) {
                foreach ($alts as &$altItem) {
                    if (is_array($altItem)) {
                        $altItem = $usdaVerifier->verifyMeal($altItem);
                        $verifiedIngs = extractVerifiedIngredientList($altItem);
                        if (empty($altItem['instructions']) || !is_array($altItem['instructions'])) {
                            $altItem['instructions'] = $planner->generateCookingInstructions($altItem['name'] ?? 'Meal', $verifiedIngs);
                        }
                    }
                }
                unset($altItem);
            }
            echo json_encode(['success' => (bool)$result, 'alternatives' => $alts, 'error' => $result ? '' : 'Failed to fetch.']);
            exit;
        }

        if ($_POST['action'] === 'get_cooking_instructions') {
            $mealName = $_POST['meal_name'] ?? 'Meal';
            $ingredients = json_decode($_POST['ingredients'] ?? '[]', true);
            if (!is_array($ingredients)) $ingredients = [];

            $steps = $planner->generateCookingInstructions($mealName, $ingredients);
            echo json_encode([
                'success' => !empty($steps),
                'instructions' => $steps
            ]);
            exit;
        }

        if ($_POST['action'] === 'replace_meal') {
            $dayIndex = (int)$_POST['day_index'];
            $mealIndex = (int)$_POST['meal_index'];
            $newMeal = json_decode($_POST['new_meal'], true);

            if (is_array($newMeal)) {
                $newMeal = $usdaVerifier->verifyMeal($newMeal);
                $verifiedIngs = extractVerifiedIngredientList($newMeal);
                if (empty($newMeal['instructions']) || !is_array($newMeal['instructions'])) {
                    $newMeal['instructions'] = $planner->generateCookingInstructions(
                        $newMeal['name'] ?? 'Meal',
                        $verifiedIngs
                    );
                }
            }

            if (isset($_SESSION['meal_plan'])) {
                $currentPlan = $_SESSION['meal_plan'];
                $currentPlan['days'][$dayIndex]['meals'][$mealIndex] = $newMeal;
                $currentPlan = $usdaVerifier->verifyMealPlan($currentPlan);
                $_SESSION['meal_plan'] = $currentPlan;
                $updateStmt = $conn->prepare("UPDATE users SET meal_plan = ? WHERE id = ?");
                $updateStmt->execute([json_encode($currentPlan), $user_id]);
                echo json_encode(['success' => true, 'meal' => $newMeal, 'avg_calories' => $currentPlan['summary']['total_avg_calories'] ?? null]);
            } else {
                echo json_encode(['success' => false, 'error' => 'Session expired.']);
            }
            exit;
        }

        if ($_POST['action'] === 'toggle_meal_status') {
            $dayIndex = (int)$_POST['day_index'];
            $mealIndex = (int)$_POST['meal_index'];
            $isCompleted = filter_var($_POST['completed'], FILTER_VALIDATE_BOOLEAN) || $_POST['completed'] === 'true';
            $calories = (int)$_POST['calories'];

            $stmtUser = $conn->prepare("SELECT completed_meals, total_calories, meal_progress FROM users WHERE id = ?");
            $stmtUser->execute([$user_id]);
            $userData = $stmtUser->fetch();

            $completedMeals = (int)($userData['completed_meals'] ?? 0);
            $totalCalories = (int)($userData['total_calories'] ?? 0);
            $progress = json_decode($userData['meal_progress'] ?? '{}', true);
            if (!is_array($progress)) {
                $progress = [];
            }

            $mealKey = "day_{$dayIndex}_meal_{$mealIndex}";
            $alreadyChecked = !empty($progress[$mealKey]);

            if ($isCompleted && !$alreadyChecked) {
                $progress[$mealKey] = true;
                $completedMeals += 1;
                $totalCalories += $calories;
            } elseif (!$isCompleted && $alreadyChecked) {
                unset($progress[$mealKey]);
                $completedMeals = max(0, $completedMeals - 1);
                $totalCalories = max(0, $totalCalories - $calories);
            }

            $updateStmt = $conn->prepare("UPDATE users SET completed_meals = ?, total_calories = ?, meal_progress = ? WHERE id = ?");
            $saved = $updateStmt->execute([$completedMeals, $totalCalories, json_encode($progress), $user_id]);

            if ($saved) {
                echo json_encode(['success' => true, 'completed_meals' => $completedMeals, 'total_calories' => $totalCalories]);
            } else {
                echo json_encode(['success' => false, 'error' => 'Database update failed.']);
            }
            exit;
        }

        if ($_POST['action'] === 'share_meal_plan') {
            $nutritionist_id = (int)($_POST['nutritionist_id'] ?? 0);
            if ($nutritionist_id <= 0) {
                echo json_encode(['success' => false, 'error' => 'Please select a valid nutritionist.']);
                exit;
            }

            if (!isset($_SESSION['meal_plan'])) {
                echo json_encode(['success' => false, 'error' => 'No active meal plan found to share.']);
                exit;
            }

            $clientStmt = $conn->prepare("SELECT * FROM users WHERE id = ?");
            $clientStmt->execute([$user_id]);
            $clientData = $clientStmt->fetch(PDO::FETCH_ASSOC) ?: [];

            $rawWeight = $clientData['weight'] ?? ($clientData['weight_kg'] ?? null);
            $rawHeight = $clientData['height'] ?? ($clientData['height_cm'] ?? null);

            $cWeight  = ($rawWeight !== null && $rawWeight !== '' && (float)$rawWeight > 0) ? (float)$rawWeight : null;
            $cHeight  = ($rawHeight !== null && $rawHeight !== '' && (float)$rawHeight > 0) ? (float)$rawHeight : null;
            $cAgeNum  = !empty($clientData['age']) ? (int)$clientData['age'] : 25;
            $cBmiInfo = computeBmiProfile($cHeight, $cWeight, $cAgeNum);

            $cWeightText = $cWeight !== null ? (rtrim(rtrim(number_format($cWeight, 2, '.', ''), '0'), '.') . 'kg') : '---';
            $cHeightText = $cHeight !== null ? (rtrim(rtrim(number_format($cHeight, 2, '.', ''), '0'), '.') . 'cm') : '---';
            $cBmiText = $cBmiInfo['has_metrics'] ? ($cBmiInfo['bmi_display'] . ' (' . $cBmiInfo['category'] . ')') : '---';

            $cAge     = !empty($clientData['age']) ? $clientData['age'] : '---';
            $cGoal    = $cBmiInfo['has_metrics']
                ? $cBmiInfo['recommended_goal']
                : (!empty($clientData['goal']) ? formatGoalDisplay($clientData['goal']) : 'Maintain Weight');
            $cActivity = $clientData['activity'] ?? 'Moderate';
            $cDiet    = $clientData['diet_type'] ?? 'Balanced';
            $rawAllergy = trim($clientData['allergies'] ?? '');
            $cAllergy = (empty($rawAllergy) || strtolower($rawAllergy) === 'none') ? 'None' : $rawAllergy;

            $plan = $_SESSION['meal_plan'];
            
            $summaryHtml = '<div style="background: #ffffff; border: 1px solid #e3ebe6; border-radius: 16px; padding: 16px; box-shadow: 0 4px 15px rgba(27,61,48,0.06); max-width: 480px; font-family: Inter, sans-serif; color: #193028;">';
            $summaryHtml .= '<div style="display: flex; align-items: center; justify-content: space-between; border-bottom: 1px solid #e3ebe6; padding-bottom: 10px; margin-bottom: 12px;">';
            $summaryHtml .= '<div style="display: flex; align-items: center; gap: 8px;"><span style="font-size: 20px;">🥗</span><div><strong style="font-size: 14px; display: block;">Shared Weekly Meal Plan</strong><span style="font-size: 11px; color: #6c7b75;">Ingredients & Macros Verified via USDA Foundation</span></div></div>';
            $summaryHtml .= '<span style="background: #e8f5ed; color: #3b8f63; font-size: 11px; font-weight: 700; padding: 4px 8px; border-radius: 99px;">' . ($plan['summary']['total_avg_calories'] ?? '---') . ' kcal/day</span>';
            $summaryHtml .= '</div>';

            $summaryHtml .= '<div style="background: #f4f8f5; border: 1px solid #d5e5dc; border-radius: 10px; padding: 10px; margin-bottom: 12px; font-size: 11px; color: #245848;">';
            $summaryHtml .= '<div style="font-weight: 700; margin-bottom: 4px; text-transform: uppercase; letter-spacing: 0.05em; color: #173b32;">👤 Client Body Profile & Goals:</div>';
            $summaryHtml .= '<div style="display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 4px;">';
            $summaryHtml .= '<div><b>Age/Wt/Ht:</b> ' . htmlspecialchars((string)$cAge) . 'yo | ' . htmlspecialchars($cWeightText) . ' | ' . htmlspecialchars($cHeightText) . '</div>';
            $summaryHtml .= '<div><b>BMI:</b> ' . htmlspecialchars($cBmiText) . '</div>';
            $summaryHtml .= '<div><b>Goal:</b> ' . htmlspecialchars($cGoal) . '</div>';
            $summaryHtml .= '<div><b>Activity:</b> ' . htmlspecialchars($cActivity) . '</div>';
            $summaryHtml .= '<div style="grid-column: 1 / -1;"><b>Diet/Allergy:</b> ' . htmlspecialchars($cDiet) . ' (' . htmlspecialchars($cAllergy) . ')</div>';
            $summaryHtml .= '</div>';
            $summaryHtml .= '</div>';

            $summaryHtml .= '<div onwheel="event.stopPropagation();" ontouchmove="event.stopPropagation();" onscroll="event.stopPropagation();" style="display: flex; flex-direction: column; gap: 8px; max-height: 380px; overflow-y: auto; padding-right: 4px; overscroll-behavior: contain; touch-action: pan-y;">';
            foreach ($plan['days'] as $d) {
                $summaryHtml .= '<div style="background: #f7faf6; border: 1px solid #e3ebe6; border-radius: 10px; padding: 10px;">';
                $summaryHtml .= '<div style="font-size: 12px; font-weight: 700; color: #3b8f63; margin-bottom: 6px;">Day ' . $d['day_number'] . ' <span style="color: #6c7b75; font-weight: 400;">(' . ($d['date'] ?? '') . ')</span></div>';
                foreach ($d['meals'] as $m) {
                    $summaryHtml .= '<div style="font-size: 12px; margin-bottom: 4px; display: flex; justify-content: space-between; align-items: center;">';
                    $summaryHtml .= '<span><b>' . $m['type'] . ':</b> ' . htmlspecialchars($m['name']) . '</span>';
                    $summaryHtml .= '<span style="color: #6c7b75; font-size: 11px; background: #fff; padding: 2px 6px; border-radius: 6px; border: 1px solid #e3ebe6;">' . $m['calories'] . ' cal</span>';
                    $summaryHtml .= '</div>';
                }
                $summaryHtml .= '</div>';
            }
            $summaryHtml .= '</div>';
            $summaryHtml .= '<div style="margin-top: 12px; display: flex; justify-content: space-between; align-items: center;"><span style="font-size: 10px; color: #6c7b75; font-style: italic;">Generated by AI Diet Planner · USDA Foundation Verified Ingredients</span>';
            $summaryHtml .= '<a href="nutritionist_edit_plan.php?client_id=' . $user_id . '" style="background: #0c6bba; color: #fff; font-size: 11px; font-weight: 700; padding: 4px 10px; border-radius: 6px; text-decoration: none;">✏️ Edit Plan</a></div>';
            $summaryHtml .= '</div>';

            $msgStmt = $conn->prepare("INSERT INTO messages (sender_id, receiver_id, message, created_at, status) VALUES (?, ?, ?, NOW(), 0)");
            $sent = $msgStmt->execute([$user_id, $nutritionist_id, trim($summaryHtml)]);

            if ($sent) {
                echo json_encode(['success' => true]);
            } else {
                echo json_encode(['success' => false, 'error' => 'Failed to send message to database.']);
            }
            exit;
        }

    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        exit;
    }
}

/* =========================================================
   FETCH USER PROFILE DATA, UNREAD MESSAGES & SAVED MEAL PLAN
========================================================= */
$userCols = getUserTableColumns($conn);
$hasGoalCol = in_array('goal', $userCols, true);
$hasBmiCol = in_array('bmi', $userCols, true);
$hasBmiCatCol = in_array('bmi_category', $userCols, true);

$stmt = $conn->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$user_id]);
$user = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

$userFullName  = $user['fullname'] ?? 'User';
$userAge       = !empty($user['age']) ? (int)$user['age'] : 25;

$rawDbWeight   = $user['weight'] ?? ($user['weight_kg'] ?? null);
$rawDbHeight   = $user['height'] ?? ($user['height_cm'] ?? null);

$hasSavedWeight = ($rawDbWeight !== null && $rawDbWeight !== '' && is_numeric($rawDbWeight) && (float)$rawDbWeight > 0);
$hasSavedHeight = ($rawDbHeight !== null && $rawDbHeight !== '' && is_numeric($rawDbHeight) && (float)$rawDbHeight > 0);

$userWeight    = $hasSavedWeight ? (float)$rawDbWeight : 70.0;
$userHeight    = $hasSavedHeight ? (float)$rawDbHeight : 170.0;

$bmiProfile    = computeBmiProfile(
    $hasSavedHeight ? $userHeight : null,
    $hasSavedWeight ? $userWeight : null,
    $userAge
);

$existingGoalCode = !empty($user['goal']) ? normalizeGoalCode($user['goal']) : 'maintain';

if ($bmiProfile['has_metrics']) {
    $goalCode = $bmiProfile['recommended_code'];
    $userGoal = $bmiProfile['recommended_goal'];

    if ($hasGoalCol && $existingGoalCode !== $goalCode) {
        $syncCols = ["goal = ?"];
        $syncVals = [$goalCode];
        if ($hasBmiCol && $bmiProfile['bmi'] !== null) {
            $syncCols[] = "bmi = ?";
            $syncVals[] = (float)$bmiProfile['bmi'];
        }
        if ($hasBmiCatCol && !empty($bmiProfile['category'])) {
            $syncCols[] = "bmi_category = ?";
            $syncVals[] = $bmiProfile['category'];
        }
        $syncVals[] = $user_id;
        try {
            $syncStmt = $conn->prepare("UPDATE users SET " . implode(", ", $syncCols) . " WHERE id = ?");
            $syncStmt->execute($syncVals);
            $user['goal'] = $goalCode;
        } catch (Exception $e) {
            // Ignore optional sync error
        }
    }
} else {
    $goalCode = $existingGoalCode;
    $userGoal = formatGoalDisplay($goalCode);
}

$userActivity  = $user['activity'] ?? 'Moderate';
$userDietType  = $user['diet_type'] ?? 'Balanced';

$rawAllergies  = trim($user['allergies'] ?? '');
$userAllergies = (empty($rawAllergies) || strtolower($rawAllergies) === 'none') ? 'None' : $rawAllergies;

$mealProgress  = json_decode($user['meal_progress'] ?? '{}', true);
if (!is_array($mealProgress)) {
    $mealProgress = [];
}

$nutri_list_stmt = $conn->query("SELECT id, fullname FROM nutritionist");
$all_nutritionists = $nutri_list_stmt->fetchAll(PDO::FETCH_ASSOC);

$unread_count = 0;
try {
    $count_stmt = $conn->prepare("SELECT COUNT(*) as total FROM messages WHERE receiver_id = ? AND status = 0");
    $count_stmt->execute([$user_id]);
    $row = $count_stmt->fetch();
    if ($row) {
        $unread_count = (int)$row['total'];
    }
} catch (Exception $e) {
    $unread_count = 0;
}

$mealPlan = null;
if (isset($_SESSION['meal_plan'])) {
    $mealPlan = $_SESSION['meal_plan'];
} elseif (!empty($user['meal_plan'])) {
    $mealPlan = json_decode($user['meal_plan'], true);
    $_SESSION['meal_plan'] = $mealPlan;
}

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['action'])) {
    if (isset($_POST['reset_plan'])) {
        unset($_SESSION['meal_plan']);
        $clearStmt = $conn->prepare("UPDATE users SET meal_plan = NULL, meal_progress = NULL, completed_meals = 0, total_calories = 0 WHERE id = ?");
        $clearStmt->execute([$user_id]);
        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    }

    try {
        $planner = new NutriAI();
        
        $_POST['goal'] = $userGoal;
        $_POST['bmi'] = $bmiProfile['bmi_display'];
        $_POST['bmi_category'] = $bmiProfile['category'];
        $_POST['allergies'] = $userAllergies;
        $_POST['dietType'] = $userDietType;
        $_POST['age'] = $userAge;
        $_POST['weight'] = $userWeight;
        $_POST['height'] = $userHeight;
        $_POST['activityLevel'] = $userActivity;

        $mealPlan = $planner->generateMealPlan($_POST);
        if ($mealPlan && isset($mealPlan['days']) && is_array($mealPlan['days'])) {
            $currentTime = new DateTime();
            $currentHour = (int)$currentTime->format('G');

            if ($currentHour >= 20) {
                $startDate = new DateTime('tomorrow');
            } else {
                $startDate = new DateTime(); 
            }

            foreach ($mealPlan['days'] as $index => &$day) {
                $day['day_number'] = $index + 1;
                $day['date'] = $startDate->format('F d, Y');
                $startDate->modify('+1 day');

                if (!empty($day['meals']) && is_array($day['meals'])) {
                    foreach ($day['meals'] as &$mItem) {
                        if (is_array($mItem)) {
                            $mItem = $usdaVerifier->verifyMeal($mItem);
                            $verifiedIngs = extractVerifiedIngredientList($mItem);
                            if (empty($mItem['instructions']) || !is_array($mItem['instructions'])) {
                                $mItem['instructions'] = $planner->generateCookingInstructions(
                                    $mItem['name'] ?? 'Meal',
                                    $verifiedIngs
                                );
                            }
                        }
                    }
                    unset($mItem);
                }
            }
            unset($day);

            $mealPlan = $usdaVerifier->verifyMealPlan($mealPlan);

            $_SESSION['meal_plan'] = $mealPlan;
            $updateStmt = $conn->prepare("UPDATE users SET meal_plan = ? WHERE id = ?");
            $updateStmt->execute([json_encode($mealPlan), $user_id]);
        } else {
            $error = "The AI service returned an empty response. Please try again.";
        }
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

$weightDisplayVal = rtrim(rtrim(number_format($userWeight, 2, '.', ''), '0'), '.');
$heightDisplayVal = rtrim(rtrim(number_format($userHeight, 2, '.', ''), '0'), '.');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>AI Diet Planner · Weekly Meal Plan</title>

<meta property="og:title" content="AI-Based Diet & Nutritional Planner" />
<meta property="og:description" content="Personal nutrition assistant and custom meal planner." />
<meta property="og:image" content="https://capstone-ai-based-diet.onrender.com/assets/images/logo.png" />
<meta property="og:url" content="https://capstone-ai-based-diet.onrender.com/" />
<meta property="og:type" content="website" />

<link rel="icon" href="data:image/svg+xml,<svg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 100 100%22><text y=%22.9em%22 font-size=%2290%22>🥗</text></svg>">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">
<script src="https://cdnjs.cloudflare.com/ajax/libs/html2canvas/1.4.1/html2canvas.min.js" nonce="<?= htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') ?>"></script>

<style nonce="<?= htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') ?>">
:root{
  --navy:#173b32;
  --navy-2:#245848;
  --green:#3b8f63;
  --green-soft:#e8f5ed;
  --cream:#f7faf6;
  --card:#ffffff;
  --text:#193028;
  --muted:#6c7b75;
  --border:#e3ebe6;
  --danger:#dc2626;
  --shadow:0 10px 30px rgba(27,61,48,.08);
  --radius:18px;
}
*{box-sizing:border-box}
body{margin:0;background:var(--cream);color:var(--text);font-family:Inter,ui-sans-serif,system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",Arial,sans-serif;}
a,button,input,select{font:inherit} a{color:inherit;text-decoration:none}
.app{min-height:100vh;display:flex;position:relative;}

/* SIDEBAR STYLES */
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

/* MODALS */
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
.logout-modal-icon.green { background: #e8f5ed; color: var(--green); }
.logout-modal-icon.purple { background: #f3e8ff; color: #8b5cf6; }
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
.btn-modal-ok {
  flex: 1; height: 44px; background: var(--green); color: #ffffff; border: none; border-radius: 12px;
  font-weight: 650; font-size: 14px; display: inline-flex; align-items: center; justify-content: center;
  cursor: pointer; transition: background 0.2s, transform 0.2s;
}
.btn-modal-ok:hover { background: #2e714e; transform: translateY(-1px); }

/* MAIN CONTENT */
.main{flex:1;padding:26px clamp(18px,4vw,48px) 48px; min-width:0;}
.topbar{display:flex;align-items:center;justify-content:space-between;gap:16px;margin-bottom:24px}
.topbar-left{display:flex;align-items:center;gap:12px}
.menu-btn{display:none;border:1px solid var(--border);background:#fff;width:44px;height:44px;border-radius:12px;cursor:pointer;color:var(--text)}
.eyebrow{font-size:12px;font-weight:800;color:var(--green);text-transform:uppercase;letter-spacing:.1em}
.eyebrow-light{color:#9be4b8}
.topbar h1{font-size:clamp(25px,3vw,34px);margin:5px 0 0;letter-spacing:-.7px}
.profile{
  display:flex;align-items:center;gap:10px;padding:7px 11px 7px 7px;
  background:#fff;border:1px solid var(--border);border-radius:999px;
  text-decoration:none;transition:border-color .2s,box-shadow .2s;
}
.profile:hover{border-color:#b9d5ca;box-shadow:0 4px 12px rgba(27,61,48,.06)}
.avatar{width:34px;height:34px;border-radius:50%;display:grid;place-items:center;background:var(--green-soft);color:var(--green);font-weight:800}
.profile-name{font-size:13px;font-weight:700;max-width:150px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}

.panel{background:#fff;border:1px solid var(--border);border-radius:24px;box-shadow:var(--shadow);overflow:hidden}
.panel-head{padding:26px clamp(20px,4vw,36px);border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;}
.panel-head h2{margin:0}
.bmi-banner{
  display:inline-flex;align-items:center;gap:10px;
  padding:8px 14px;border-radius:999px;font-size:13px;font-weight:750;
  border:1px solid var(--border);
}
.bmi-banner.bmi-good{background:#e8f5ed;color:#15803d;border-color:#bbf7d0;}
.bmi-banner.bmi-warn{background:#fef3c7;color:#b45309;border-color:#fde68a;}
.bmi-banner.bmi-alert{background:#fee2e2;color:#b91c1c;border-color:#fecaca;}
.bmi-banner.bmi-neutral{background:#f1f5f9;color:#475569;border-color:#cbd5e1;}
.auto-goal-hint{
  margin:0 0 18px;
  padding:10px 14px;
  border-radius:12px;
  background:#f4f8f5;
  border:1px solid #d5e5dc;
  font-size:12.5px;
  color:#245848;
  display:flex;
  align-items:center;
  justify-content:space-between;
  gap:10px;
  flex-wrap:wrap;
}
.auto-goal-hint a{color:var(--green);font-weight:700;text-decoration:underline;}

.form{padding:clamp(20px,4vw,36px)}
.form-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:18px;margin-bottom:18px;}
.field label{display:block;font-size:13px;font-weight:750;margin:0 0 8px}
.field input, .field select{width:100%;min-height:48px;padding:0 14px;border:1px solid var(--border);border-radius:12px;background:#f4f8f5;color:var(--muted);outline:none;font-size:16px;}
.field input:disabled { cursor:not-allowed; }
.field select.active-select { background:#fff; cursor:pointer; color:var(--text); border-color:var(--green); box-shadow: 0 4px 10px rgba(59,143,99,0.1); }

.actions{display:flex;gap:10px;margin-top:24px; flex-wrap:wrap;}
.actions-bottom{margin-bottom:20px;}
.inline-form{display:inline;}
.btn{min-height:46px;padding:0 18px;border-radius:12px;border:1px solid transparent;display:inline-flex;align-items:center;justify-content:center;gap:8px;font-weight:750;font-size:14px;cursor:pointer; text-decoration:none;}
.btn-primary{background:var(--green);color:#fff;box-shadow:0 8px 18px rgba(59,143,99,.18)}
.btn-secondary{background:#fff;color:var(--navy);border-color:var(--border)}
.btn-share { background: #0c6bba; color: #fff; box-shadow: 0 8px 18px rgba(12,107,186,.18); }
.btn-social { background: #8b5cf6; color: #fff; box-shadow: 0 8px 18px rgba(139,92,246,.18); }
.btn-download { background: #0284c7; color: #fff; box-shadow: 0 8px 18px rgba(2,132,199,.18); }

.result-layout { display: flex; gap: 24px; align-items: flex-start; }
.plan-col { flex: 1; min-width: 0; display: grid; gap: 18px; }
.alt-col { width: 380px; flex-shrink: 0; position: sticky; top: 24px; }

.alt-panel { background: #fff; border: 1px solid var(--border); border-radius: 20px; padding: 24px; box-shadow: var(--shadow); }
.alt-panel h3 { margin: 0 0 16px; font-size: 20px; display:flex; align-items:center; gap:8px;}
.alt-magic-icon{color:var(--green);}
.alt-panel .empty-state { text-align:center; color:var(--muted); padding: 40px 20px; font-size:14px; background:#f4f8f5; border-radius:12px; border:1px dashed #c8ebd5; }
.alt-empty-icon{font-size:24px; margin-bottom:12px; color:#9fc2b4; display:block;}
.alt-card { border:1px solid var(--border); border-radius:16px; padding:16px; margin-bottom:16px; background:#fafcfb;}
.alt-card h4 { margin:0 0 8px; font-size:16px;}
.alt-card p { margin:0 0 12px; font-size:12px; color:var(--muted);}
.btn-select-alt { width:100%; background:var(--green-soft); color:var(--green); border:1px solid #c8ebd5; border-radius:8px; padding:10px; font-weight:700; cursor:pointer;}

.summary{background:linear-gradient(135deg,var(--navy),#245848);border-radius:22px;padding:26px;color:#fff;display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;}
.summary h2{margin:0;font-size:clamp(25px,3vw,34px);}
.verified-pill{display:inline-flex;align-items:center;gap:6px;margin-top:8px;background:rgba(155,228,184,0.16);border:1px solid rgba(155,228,184,0.35);color:#d7f7e3;font-size:11.5px;font-weight:700;padding:4px 10px;border-radius:999px;}
.calorie{background:rgba(255,255,255,.1);border:1px solid rgba(255,255,255,.1);border-radius:16px;padding:14px 20px;text-align:center;}
.calorie small{display:block;color:#b8d2c8;text-transform:uppercase;font-size:10px;font-weight:800;}
.calorie strong{display:block;color:#9be4b8;font-size:23px;}
.day{background:#fff;border:1px solid var(--border);border-radius:20px;overflow:hidden}
.day-head{display:flex;align-items:center;justify-content:space-between;padding:17px 22px;background:#f4f8f5;border-bottom:1px solid var(--border)}
.day-head h3{margin:0;font-size:17px; display:flex; gap:10px;align-items:center;}
.day-date {font-size:13px; color:var(--muted); font-weight:600;}
.day-head button{border:1px solid var(--border);background:#fff;border-radius:99px;padding:7px 10px;cursor:pointer;font-size:12px;font-weight:750;}
.meals{padding:20px 22px}
.meals.collapsed{display:none;}
.meal{display:grid;grid-template-columns:165px minmax(0,1fr);gap:20px;padding:0 0 22px;margin-bottom:22px;border-bottom:1px solid var(--border); transition: opacity 0.2s;}
.meal.completed { opacity: 0.65; }
.meal.completed .m-name { text-decoration: line-through; color: var(--muted); }
.meal:last-child{margin:0;padding:0;border:0}
.meal-type-wrapper { display: flex; flex-direction: column; gap: 8px; }
.meal-type{font-size:11px;font-weight:850;text-transform:uppercase;color:var(--green);background:var(--green-soft);padding:6px 9px;border-radius:999px; width: fit-content;}
.meal-cal{font-size:12px;color:var(--muted);font-weight:650}
.meal-usda-tag{font-size:10.5px;font-weight:700;color:#245848;background:#eef7f1;border:1px solid #cce5d6;padding:3px 8px;border-radius:999px;width:fit-content;}
.meal-actions-mini {display:flex; gap:6px; margin-top:6px; flex-wrap:wrap;}
.btn-mini {background:#fff; border:1px solid var(--border); border-radius:8px; padding:6px 10px; font-size:11px; font-weight:700; color:var(--navy); cursor:pointer; display:inline-flex; align-items:center; gap:5px; transition:all 0.15s ease;}
.btn-mini:hover {transform:translateY(-1px);}
.btn-instruction {color:#2e714e; border-color:#b8dec7; background:#eaf7ef;}
.btn-instruction i {color:#28a745; font-size:12px;}
.btn-instruction:hover {background:#dcf2e5; border-color:#8cc8a5;}
.btn-alts{color:#0c6bba; border-color:#b6dcf9; background:#e8f4fc;}
.meal h4{font-size:19px;margin:0 0 12px}
.macros{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:9px}
.macros-2col{grid-template-columns:repeat(2, minmax(0,1fr)); margin-bottom:18px;}
.macro{background:#f7faf8;border:1px solid var(--border);border-radius:11px;padding:10px;text-align:center}
.macro small{display:block;text-transform:uppercase;font-size:9px;font-weight:800;color:#8a9892}.macro b{display:block;font-size:12px;}
.ingredients{display:flex;flex-wrap:wrap;gap:7px;margin-top:12px}
.ingredient{background:#f3f5f4;border:1px solid var(--border);padding:5px 9px;border-radius:999px;font-size:11px;color:#596963}
.ingredient.verified-ing{background:#e8f5ed;border-color:#b8dec7;color:#1b4d38;font-weight:600;}

.meal-checkbox-wrapper { display: flex; align-items: center; gap: 6px; margin-top: 8px; font-size: 12px; font-weight: 700; color: var(--green); cursor: pointer; }
.meal-checkbox-wrapper input { width: 16px; height: 16px; accent-color: var(--green); cursor: pointer; }

/* KABI LOADING OVERLAY */
.kabi-loading-overlay {
  position: fixed; inset: 0; background: rgba(23, 59, 50, 0.92); backdrop-filter: blur(12px);
  display: none; align-items: center; justify-content: center; z-index: 99999;
  flex-direction: column; gap: 22px; color: #fff; opacity: 0; transition: opacity 0.3s ease;
}
.kabi-loading-overlay.active { display: flex; opacity: 1; }
.kabi-spinner-box { position: relative; width: 120px; height: 120px; display: flex; align-items: center; justify-content: center; }
.kabi-ring { position: absolute; inset: 0; border: 4px solid rgba(255, 255, 255, 0.15); border-top: 4px solid #3b8f63; border-radius: 50%; animation: kabiSpin 1.2s linear infinite; }
.kabi-logo-center { width: 84px; height: 84px; background: #ffffff; border-radius: 50%; display: grid; place-items: center; font-size: 40px; box-shadow: 0 10px 30px rgba(0, 0, 0, 0.35); animation: kabiPulse 1.5s ease-in-out infinite; }
.kabi-text-box{text-align: center; max-width: 360px; padding: 0 15px;}
.kabi-title{margin: 0 0 6px; font-size: 21px; font-weight: 700; letter-spacing: -0.5px;}
.kabi-subtitle{margin: 0 0 14px; font-size: 13px; color: #b8d2c8; line-height: 1.5;}
.kabi-countdown-badge{font-size: 13px; font-weight: 700; color: #9be4b8; background: rgba(255,255,255,0.08); border: 1px solid rgba(255,255,255,0.15); padding: 6px 16px; border-radius: 99px; display: inline-block;}
@keyframes kabiSpin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }
@keyframes kabiPulse { 0%, 100% { transform: scale(1); } 50% { transform: scale(1.08); } }

/* MODALS */
.modal-overlay {position: fixed; inset: 0; background: rgba(23, 59, 50, 0.5); backdrop-filter: blur(3px); display: flex; align-items: center; justify-content: center; z-index: 9999;opacity: 0; visibility: hidden; transition: 0.25s;}
.modal-overlay.active { opacity: 1; visibility: visible; }
.modal-card {background: #ffffff; width: 92%; max-width: 500px; border-radius: 22px; padding: 28px 24px; position:relative; max-height: 90vh; overflow-y: auto; box-shadow: 0 24px 48px rgba(18, 48, 39, 0.22);}
.modal-card-sm{max-width: 420px;}
.modal-close {position:absolute; top:20px; right:20px; background:#f4f8f5; border:1px solid var(--border); width:34px; height:34px; border-radius:50%; display:grid; place-items:center; font-size:20px; color:var(--text); cursor:pointer; transition:background 0.2s;}
.modal-close:hover {background:var(--green-soft); color:var(--green);}

.modal-field-wrap{margin-bottom:20px; text-align: left;}
.modal-select-label{font-size: 11px; font-weight: 700; color: var(--muted); text-transform: uppercase; margin-bottom: 6px;}
.modal-select{width:100%; min-height:44px; padding:0 12px; border:1px solid var(--border); border-radius:12px; background:#fff; font-size:14px; color: var(--text);}
.copy-link-row{display:flex; gap:8px; margin-bottom:18px;}
.share-link-input{width:100%; min-height:42px; padding:0 12px; border:1px solid var(--border); border-radius:10px; background:#f9fafb; font-size:12px; color:var(--muted);}
.btn-copy-link{min-width: 90px; height: 42px; font-size: 13px;}
.social-grid{display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; margin-bottom: 20px;}
.social-btn{color:#fff; padding:10px; border-radius:10px; font-size:12px; font-weight:700; text-align:center;}
.social-fb{background:#1877f2;}
.social-tw{background:#1da1f2;}
.social-wa{background:#25d366;}
.mo-header-badge{display:flex; align-items:center; gap:8px; margin-bottom:6px;}
.mo-title{margin:0 0 18px; font-size:21px; line-height:1.3; padding-right:28px;}
.mo-ing-list{font-size:13.5px; color:var(--text); padding-left:18px; line-height:1.65; margin:0;}
.mo-inst-box{margin-bottom:4px;}
.mo-book-icon{color:#28a745;}
.mo-note{font-size:11.5px; color:var(--muted); margin:0 0 10px;}

.modal-section-box { background:#f8fbf9; border:1px solid var(--border); border-radius:14px; padding:14px 16px; margin-bottom:16px; }
.modal-section-title { font-size:13px; font-weight:800; color:var(--navy); margin:0 0 10px; display:flex; align-items:center; gap:7px; text-transform:uppercase; letter-spacing:0.04em; }
.modal-section-icon{color:var(--green);}
.instruction-steps { list-style:none; padding:0; margin:0; display:flex; flex-direction:column; gap:10px; }
.instruction-steps li { display:flex; align-items:flex-start; gap:10px; font-size:13.5px; color:var(--text); line-height:1.55; background:#ffffff; border:1px solid var(--border); padding:10px 12px; border-radius:11px; }
.step-badge { flex-shrink:0; width:24px; height:24px; border-radius:50%; background:var(--green-soft); color:var(--green); font-weight:800; font-size:12px; display:grid; place-items:center; margin-top:1px; }

.overlay{display:none}
@media(max-width:1100px) { .result-layout { flex-direction: column-reverse; } .alt-col { width: 100%; position: static; } }
@media(max-width:720px){ 
  .app{display:block} 
  .sidebar{
    position:fixed;left:0;top:0;bottom:0;min-height:100vh;
    transform:translateX(-105%);box-shadow:20px 0 40px rgba(0,0,0,.16);
  } 
  .sidebar.open{transform:translateX(0)} 
  .overlay{position:fixed;inset:0;background:rgba(12,28,22,.42);z-index:15;}
  .overlay.show{display:block}
  .main{padding:17px 15px 35px} 
  .menu-btn{display:grid;place-items:center} 
  .meal{grid-template-columns:1fr;gap:10px} 
  .form-grid{grid-template-columns:1fr} 
  .profile-name{display:none}
}
</style>
</head>
<body>
<div class="app">
  <div class="overlay" id="overlay" aria-hidden="true"></div>

  <!-- KABI LOADING OVERLAY -->
  <div id="kabiLoadingOverlay" class="kabi-loading-overlay">
    <div class="kabi-spinner-box">
      <div class="kabi-ring"></div>
      <div class="kabi-logo-center">🥗</div>
    </div>
    <div class="kabi-text-box">
      <h3 class="kabi-title">Kabi is preparing a meal plan...</h3>
      <p class="kabi-subtitle">Please bear with us, building and verifying ingredients &amp; macros with USDA Foundation data!</p>
      <div id="kabiCountdown" class="kabi-countdown-badge">
        Tinatayang natitira: ~12 segundo
      </div>
    </div>
  </div>

  <!-- SIDEBAR NAVIGATION -->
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
      <a href="dashboard.php"><span class="nav-icon">⌂</span>Dashboard</a>
      <a class="active" href="generate_weekly.php"><span class="nav-icon">▦</span>Weekly Meal Plan</a>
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
        <div><div class="eyebrow">Custom Meal Planner</div><h1>Build your nutrition plan</h1></div>
      </div>
      <a class="profile" href="profile.php" title="View & Edit Profile">
        <div class="avatar"><?php echo htmlspecialchars(strtoupper(substr($userFullName, 0, 1))); ?></div>
        <span class="profile-name"><?php echo htmlspecialchars($userFullName); ?></span>
      </a>
    </header>

    <?php if (!empty($error)): ?>
      <div class="alert-card" style="background:#fff1f2;border:1px solid #fecdd3;color:#9f1239;padding:14px 18px;border-radius:14px;margin-bottom:18px;font-size:14px;font-weight:600;">
        <?php echo htmlspecialchars($error); ?>
      </div>
    <?php endif; ?>

    <?php if (!$mealPlan): ?>
      <section class="panel">
        <div class="panel-head">
          <h2>Create Your Diet Strategy</h2>
          <div class="bmi-banner <?php echo htmlspecialchars($bmiProfile['badge_class']); ?>">
            <i class="fa-solid fa-weight-scale"></i>
            <span>
              BMI: <?php echo htmlspecialchars($bmiProfile['bmi_display']); ?>
              (<?php echo htmlspecialchars($bmiProfile['category']); ?>)
            </span>
          </div>
        </div>
        <form method="POST" class="form" id="plannerForm">
          <div class="auto-goal-hint">
            <span><i class="fa-solid fa-wand-magic-sparkles"></i> <?php echo htmlspecialchars($bmiProfile['note']); ?></span>
            <a href="profile.php">Update Weight/Height</a>
          </div>

          <div class="form-grid">
            <div class="field">
              <label>How many days?</label>
              <select name="num_days" class="active-select" required>
                <option value="1">1 Day Plan</option>
                <option value="2">2 Days Plan</option>
                <option value="3">3 Days Plan</option>
                <option value="5">5 Days Plan</option>
                <option value="7" selected>7 Days Plan</option>
              </select>
            </div>
            <div class="field">
              <label>Weight (kg)</label>
              <input type="text" value="<?php echo htmlspecialchars($weightDisplayVal); ?>" disabled>
              <input type="hidden" name="weight" value="<?php echo htmlspecialchars($weightDisplayVal); ?>">
            </div>
            <div class="field">
              <label>Height (cm)</label>
              <input type="text" value="<?php echo htmlspecialchars($heightDisplayVal); ?>" disabled>
              <input type="hidden" name="height" value="<?php echo htmlspecialchars($heightDisplayVal); ?>">
            </div>
          </div>
          
          <div class="form-grid">
            <input type="hidden" name="age" value="<?php echo (int)$userAge; ?>">
            <input type="hidden" name="activityLevel" value="<?php echo htmlspecialchars($userActivity); ?>">
            
            <div class="field">
              <label>Goal (Auto from BMI)</label>
              <input type="text" value="<?php echo htmlspecialchars($userGoal); ?>" disabled>
              <input type="hidden" name="goal" value="<?php echo htmlspecialchars($userGoal); ?>">
            </div>

            <div class="field">
              <label>Diet Type</label>
              <input type="text" value="<?php echo htmlspecialchars($userDietType); ?>" disabled>
              <input type="hidden" name="dietType" value="<?php echo htmlspecialchars($userDietType); ?>">
            </div>
            
            <div class="field">
              <label>Food Allergies</label>
              <input type="text" value="<?php echo htmlspecialchars($userAllergies); ?>" disabled>
              <input type="hidden" name="allergies" value="<?php echo htmlspecialchars($userAllergies); ?>">
            </div>
          </div>
          <div class="actions"><button class="btn btn-primary" type="submit">✨ Generate Meal Plan</button></div>
        </form>
      </section>

    <?php else: ?>
      <input type="hidden" id="sys_diet" value="<?php echo htmlspecialchars($userDietType); ?>">
      <input type="hidden" id="sys_allergies" value="<?php echo htmlspecialchars($userAllergies); ?>">

      <div class="result-layout" id="printableMealPlan">
        <div class="plan-col">
          <div class="summary">
            <div>
              <div class="eyebrow eyebrow-light">Your personalized plan · BMI <?php echo htmlspecialchars($bmiProfile['bmi_display']); ?> (<?php echo htmlspecialchars($bmiProfile['category']); ?>) · Goal: <?php echo htmlspecialchars($userGoal); ?></div>
              <h2>Custom Meal Plan</h2>
              <div class="verified-pill">
                <i class="fa-solid fa-shield-check"></i>
                <span>
                  Ingredients &amp; Macros Verified via USDA FoodData Central (Foundation)
                  <?php if (isset($mealPlan['summary']['verified_meals'], $mealPlan['summary']['total_meals'])): ?>
                    (<?php echo (int)$mealPlan['summary']['verified_meals']; ?>/<?php echo (int)$mealPlan['summary']['total_meals']; ?> meals)
                  <?php endif; ?>
                </span>
              </div>
            </div>
            <div class="calorie"><small>Daily Average</small><strong id="summaryAvgCal"><?php echo htmlspecialchars((string)($mealPlan['summary']['total_avg_calories'] ?? '---')); ?> kcal</strong></div>
          </div>

          <?php foreach ($mealPlan['days'] as $dayIndex => $day): ?>
            <section class="day">
              <div class="day-head">
                <h3>Day <?php echo htmlspecialchars((string)$day['day_number']); ?> <span class="day-date">• <?php echo htmlspecialchars($day['date'] ?? ''); ?></span></h3>
                <button type="button" class="toggle-day">Collapse</button>
              </div>
              <div class="meals">
                <?php foreach ($day['meals'] as $mealIndex => $meal): $uid = "meal_{$dayIndex}_{$mealIndex}";
                  $mealKey = "day_{$dayIndex}_meal_{$mealIndex}";
                  $isChecked = !empty($mealProgress[$mealKey]);
                  $mealJsonEncoded = htmlspecialchars(json_encode($meal), ENT_QUOTES, 'UTF-8');
                  $matchedIngNames = [];
                  if (!empty($meal['usda_matched_details']) && is_array($meal['usda_matched_details'])) {
                      foreach ($meal['usda_matched_details'] as $md) {
                          $matchedIngNames[strtolower(trim((string)($md['ingredient'] ?? '')))] = true;
                      }
                  }
                ?>
                  <article class="meal <?php echo $isChecked ? 'completed' : ''; ?>" id="article_<?php echo $uid; ?>">
                    <div class="meal-type-wrapper">
                      <span class="meal-type"><?php echo htmlspecialchars($meal['type']); ?></span>
                      <div class="meal-cal">🔥 <?php echo htmlspecialchars((string)$meal['calories']); ?> cal</div>
                      <?php if (!empty($meal['usda_verified'])): ?>
                        <span class="meal-usda-tag"><i class="fa-solid fa-check"></i> USDA Foundation Ingredients</span>
                      <?php endif; ?>
                      
                      <label class="meal-checkbox-wrapper">
                        <input type="checkbox" class="meal-done-checkbox"
                               data-day-idx="<?php echo $dayIndex; ?>"
                               data-meal-idx="<?php echo $mealIndex; ?>"
                               data-calories="<?php echo (int)$meal['calories']; ?>"
                               <?php echo $isChecked ? 'checked' : ''; ?>>
                        <span>Done</span>
                      </label>

                      <div class="meal-actions-mini">
                        <button type="button" class="btn-mini btn-instruction" data-meal="<?php echo $mealJsonEncoded; ?>">
                          <i class="fa-solid fa-book-open"></i> Instruction
                        </button>
                        <button type="button" class="btn-mini btn-alts"
                                data-day-idx="<?php echo $dayIndex; ?>"
                                data-meal-idx="<?php echo $mealIndex; ?>"
                                data-meal-type="<?php echo htmlspecialchars($meal['type'], ENT_QUOTES, 'UTF-8'); ?>"
                                data-calories="<?php echo (int)$meal['calories']; ?>">🔄 Alts</button>
                      </div>
                    </div>
                    <div>
                      <h4 class="m-name"><?php echo htmlspecialchars($meal['name']); ?></h4>
                      <div class="macros">
                        <div class="macro"><small>Protein</small><b class="m-pro"><?php echo htmlspecialchars($meal['protein']); ?></b></div>
                        <div class="macro"><small>Carbs</small><b class="m-car"><?php echo htmlspecialchars($meal['carbs']); ?></b></div>
                        <div class="macro"><small>Fats</small><b class="m-fat"><?php echo htmlspecialchars($meal['fats']); ?></b></div>
                      </div>
                      <div class="ingredients">
                        <?php foreach (($meal['ingredients'] ?? []) as $ing):
                          $isIngVerified = isset($matchedIngNames[strtolower(trim((string)$ing))]);
                        ?>
                          <span class="ingredient <?php echo $isIngVerified ? 'verified-ing' : ''; ?>">
                            <?php echo htmlspecialchars($ing); ?><?php if ($isIngVerified): ?> ✓<?php endif; ?>
                          </span>
                        <?php endforeach; ?>
                      </div>
                    </div>
                  </article>
                <?php endforeach; ?>
              </div>
            </section>
          <?php endforeach; ?>
          
          <div class="actions actions-bottom">
            <form method="POST" class="inline-form">
              <input type="hidden" name="reset_plan" value="1">
              <button type="submit" class="btn btn-primary">↻ Create New Plan</button>
            </form>
            <button type="button" class="btn btn-share" id="openShareModalBtn">📤 Share Meal Plan to Nutritionist</button>
            <button type="button" class="btn btn-social" id="openSocialShareModalBtn">🌐 Share System Link</button>
            <button type="button" class="btn btn-download" id="downloadMealPlanBtn">📥 Download Meal Plan Image</button>
          </div>
        </div>

        <div class="alt-col">
          <div class="alt-panel" id="alternativesPanel">
            <h3><i class="fa-solid fa-wand-magic-sparkles alt-magic-icon"></i> Meal Alternatives</h3>
            <div id="altContent">
              <div class="empty-state">
                <i class="fa-solid fa-bowl-food alt-empty-icon"></i>
                Want a different meal? Click the <b>"🔄 Alts"</b> button to see other options here.
              </div>
            </div>
          </div>
        </div>
      </div>
    <?php endif; ?>
  </main>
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

<!-- SHARE MEAL PLAN MODAL -->
<div id="shareModal" class="logout-modal-overlay">
  <div class="logout-modal-card">
    <div class="logout-modal-icon green">📤</div>
    <h3>Share Meal Plan</h3>
    <p>Select a nutritionist you want to send this weekly meal plan summary to:</p>
    
    <div class="field modal-field-wrap">
      <label class="modal-select-label" for="selectNutritionist">Choose Nutritionist</label>
      <select id="selectNutritionist" class="modal-select">
        <?php if (count($all_nutritionists) > 0): ?>
          <?php foreach($all_nutritionists as $n): ?>
            <option value="<?php echo $n['id']; ?>"><?php echo htmlspecialchars($n['fullname']); ?></option>
          <?php endforeach; ?>
        <?php else: ?>
          <option value="">No nutritionists available in database</option>
        <?php endif; ?>
      </select>
    </div>

    <div class="logout-modal-actions">
      <button type="button" class="btn-modal-cancel" id="cancelShareModalBtn">Cancel</button>
      <button type="button" class="btn-modal-ok" id="btnSendShare">Send to Chat</button>
    </div>
  </div>
</div>

<!-- SOCIAL MEDIA SHARE MODAL -->
<div id="socialShareModal" class="logout-modal-overlay">
  <div class="logout-modal-card modal-card-sm">
    <div class="logout-modal-icon purple">🌐</div>
    <h3>Share System Link</h3>
    <p>Copy the system link or share your AI Diet Planner experience directly!</p>
    
    <div class="copy-link-row">
      <input type="text" id="shareLinkInput" readonly class="share-link-input" value="">
      <button type="button" id="copyShareLinkBtn" class="btn-modal-ok btn-copy-link">Copy Link</button>
    </div>

    <div class="social-grid">
      <a id="shareFacebook" href="#" target="_blank" rel="noopener noreferrer" class="social-btn social-fb"><i class="fa-brands fa-facebook"></i> Facebook</a>
      <a id="shareTwitter" href="#" target="_blank" rel="noopener noreferrer" class="social-btn social-tw"><i class="fa-brands fa-twitter"></i> Twitter</a>
      <a id="shareWhatsapp" href="#" target="_blank" rel="noopener noreferrer" class="social-btn social-wa"><i class="fa-brands fa-whatsapp"></i> WhatsApp</a>
    </div>

    <div class="logout-modal-actions">
      <button type="button" class="btn-modal-cancel" id="closeSocialShareBtn">Close</button>
    </div>
  </div>
</div>

<!-- SUCCESS NOTIFICATION CARD MODAL -->
<div id="successModal" class="logout-modal-overlay">
  <div class="logout-modal-card">
    <div class="logout-modal-icon green">✓</div>
    <h3>Success</h3>
    <p>Meal plan successfully shared to your conversation with the nutritionist!</p>
    <div class="logout-modal-actions">
      <button type="button" class="btn-modal-ok" id="closeSuccessModalBtn">OK</button>
    </div>
  </div>
</div>

<!-- MEAL COOKING INSTRUCTION MODAL -->
<div id="mealOverviewModal" class="modal-overlay">
  <div class="modal-card">
    <button type="button" class="modal-close" id="closeMealOverviewBtn" aria-label="Close instructions">&times;</button>
    <div class="mo-header-badge">
      <span class="eyebrow" id="mo_type"></span>
    </div>
    <h3 id="mo_name" class="mo-title"></h3>
    
    <div class="macros macros-2col">
      <div class="macro"><small>Calories</small><b id="mo_cal"></b></div>
      <div class="macro"><small>Protein</small><b id="mo_pro"></b></div>
      <div class="macro"><small>Carbs</small><b id="mo_car"></b></div>
      <div class="macro"><small>Fats</small><b id="mo_fat"></b></div>
    </div>

    <div class="modal-section-box">
      <h4 class="modal-section-title"><i class="fa-solid fa-basket-shopping modal-section-icon"></i> Ingredients (USDA Foundation Checked)</h4>
      <ul id="mo_ingredients" class="mo-ing-list"></ul>
    </div>

    <div class="modal-section-box mo-inst-box">
      <h4 class="modal-section-title"><i class="fa-solid fa-book-open mo-book-icon"></i> Step-by-Step Cooking Instructions</h4>
      <p class="mo-note">Preparation steps guided by verified ingredient portions (USDA FoodData Central provides food nutrient data, not cooking step verification).</p>
      <ol id="mo_instructions" class="instruction-steps"></ol>
    </div>
  </div>
</div>

<script nonce="<?= htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') ?>">
function showModal(id) {
  const el = document.getElementById(id);
  if (el) el.classList.add('active');
}
function closeModal(id) {
  const el = document.getElementById(id);
  if (el) el.classList.remove('active');
}

let loadingTimer = null;
let remainingSeconds = 12;

document.getElementById('plannerForm')?.addEventListener('submit', function() {
  const overlay = document.getElementById('kabiLoadingOverlay');
  if (overlay) {
    overlay.classList.add('active');
  }
  
  remainingSeconds = 12;
  const counterEl = document.getElementById('kabiCountdown');
  if (counterEl) {
    counterEl.textContent = `Estimated remaining: ~${remainingSeconds} seconds`;
  }
  
  if (loadingTimer) clearInterval(loadingTimer);
  loadingTimer = setInterval(() => {
    remainingSeconds--;
    if (remainingSeconds > 0) {
      if (counterEl) {
        counterEl.textContent = `Estimated remaining: ~${remainingSeconds} seconds`;
      }
    } else {
      if (counterEl) {
        counterEl.textContent = `Almost done...`;
      }
    }
  }, 1000);
});

function openShareModal() { showModal('shareModal'); }
function closeShareModal() { closeModal('shareModal'); }

function openSocialShareModal() {
  const systemUrl = window.location.origin + window.location.pathname.substring(0, window.location.pathname.lastIndexOf('/user/')) + '/index.php';
  document.getElementById('shareLinkInput').value = systemUrl;
  
  const text = encodeURIComponent("Check out my custom AI-generated weekly meal plan on AI Diet Planner!");
  const url = encodeURIComponent(systemUrl);

  document.getElementById('shareFacebook').href = `https://www.facebook.com/sharer/sharer.php?u=${url}`;
  document.getElementById('shareTwitter').href = `https://twitter.com/intent/tweet?text=${text}&url=${url}`;
  document.getElementById('shareWhatsapp').href = `https://api.whatsapp.com/send?text=${text}%20${url}`;

  showModal('socialShareModal');
}

function closeSocialShareModal() { closeModal('socialShareModal'); }

function copyShareLink() {
  const input = document.getElementById('shareLinkInput');
  input.select();
  input.setSelectionRange(0, 99999);
  navigator.clipboard.writeText(input.value);
  alert('System link successfully copied to clipboard!');
}

function downloadMealPlanAsImage() {
  const element = document.getElementById('printableMealPlan');
  alert('Preparing your meal plan to be downloaded as an image. Please wait a moment...');

  html2canvas(element, { scale: 2, useCORS: true }).then(canvas => {
    const link = document.createElement('a');
    link.download = 'My_AI_Weekly_Meal_Plan.png';
    link.href = canvas.toDataURL('image/png');
    link.click();
  }).catch(err => {
    console.error(err);
    alert('An error occurred while generating the image.');
  });
}

function closeSuccessModal() { closeModal('successModal'); }

async function submitShareMealPlan() {
  const nutriId = document.getElementById('selectNutritionist').value;
  if (!nutriId) {
    alert('Please select a nutritionist.');
    return;
  }

  const btn = document.getElementById('btnSendShare');
  btn.textContent = 'Sending...';
  btn.disabled = true;

  const formData = new FormData();
  formData.append('action', 'share_meal_plan');
  formData.append('nutritionist_id', nutriId);

  try {
    const res = await fetch(window.location.href, { method: 'POST', body: formData });
    const textRes = await res.text();
    let data;
    try {
      data = JSON.parse(textRes);
    } catch (parseErr) {
      console.error("Server response:", textRes);
      alert('May error sa server response. Pakitingnan ang console.');
      btn.textContent = 'Send to Chat';
      btn.disabled = false;
      return;
    }

    if (data.success) {
      closeShareModal();
      showModal('successModal');
    } else {
      alert('Error: ' + (data.error || 'Failed to share meal plan.'));
    }
  } catch (err) {
    console.error(err);
    alert('Network error while sharing.');
  }

  btn.textContent = 'Send to Chat';
  btn.disabled = false;
}

function showLogoutModal() {
  document.getElementById('logoutModal').classList.add('active');
}

function closeLogoutModal() {
  document.getElementById('logoutModal').classList.remove('active');
}

document.getElementById('openLogoutBtn')?.addEventListener('click', showLogoutModal);
document.getElementById('cancelLogoutBtn')?.addEventListener('click', closeLogoutModal);
document.getElementById('openShareModalBtn')?.addEventListener('click', openShareModal);
document.getElementById('cancelShareModalBtn')?.addEventListener('click', closeShareModal);
document.getElementById('btnSendShare')?.addEventListener('click', submitShareMealPlan);
document.getElementById('openSocialShareModalBtn')?.addEventListener('click', openSocialShareModal);
document.getElementById('copyShareLinkBtn')?.addEventListener('click', copyShareLink);
document.getElementById('closeSocialShareBtn')?.addEventListener('click', closeSocialShareModal);
document.getElementById('downloadMealPlanBtn')?.addEventListener('click', downloadMealPlanAsImage);
document.getElementById('closeSuccessModalBtn')?.addEventListener('click', closeSuccessModal);
document.getElementById('closeMealOverviewBtn')?.addEventListener('click', function() { closeModal('mealOverviewModal'); });

['logoutModal', 'shareModal', 'socialShareModal', 'successModal', 'mealOverviewModal'].forEach(id => {
  const modal = document.getElementById(id);
  modal?.addEventListener('click', function(e) {
    if (e.target === this) closeModal(id);
  });
});

async function toggleMealStatus(checkbox, dayIdx, mealIdx, calories) {
  const article = document.getElementById(`article_meal_${dayIdx}_${mealIdx}`);
  const isCompleted = checkbox.checked;

  if (isCompleted) { article.classList.add('completed'); } 
  else { article.classList.remove('completed'); }

  const formData = new FormData();
  formData.append('action', 'toggle_meal_status');
  formData.append('day_index', dayIdx);
  formData.append('meal_index', mealIdx);
  formData.append('completed', isCompleted);
  formData.append('calories', calories);

  try {
    const res = await fetch(window.location.href, { method: 'POST', body: formData });
    const data = await res.json();
    
    if (!data.success) {
      alert("Error saving meal progress: " + (data.error || "Please ensure your 'users' table has a 'meal_progress' column."));
      checkbox.checked = !isCompleted; 
      isCompleted ? article.classList.remove('completed') : article.classList.add('completed');
    }
  } catch (err) {
    alert("Network error: Could not save progress to database.");
    checkbox.checked = !isCompleted; 
    isCompleted ? article.classList.remove('completed') : article.classList.add('completed');
  }
}

document.querySelectorAll('.meal-done-checkbox').forEach(cb => {
  cb.addEventListener('change', function() {
    toggleMealStatus(
      this,
      parseInt(this.getAttribute('data-day-idx'), 10),
      parseInt(this.getAttribute('data-meal-idx'), 10),
      parseInt(this.getAttribute('data-calories'), 10)
    );
  });
});

function renderInstructionSteps(steps) {
  const ol = document.getElementById('mo_instructions');
  ol.innerHTML = '';
  (steps || []).forEach((stepText, idx) => {
    const cleanText = String(stepText).replace(/^(step\s*\d+[:.)\-]\s*|\d+[:.)\-]\s*)/i, '');
    const li = document.createElement('li');
    li.innerHTML = `<span class="step-badge">${idx + 1}</span><span>${escapeHtml(cleanText)}</span>`;
    ol.appendChild(li);
  });
}

function escapeHtml(str) {
  const div = document.createElement('div');
  div.textContent = str;
  return div.innerHTML;
}

async function openMealOverview(mealJsonStr) {
  try {
    const meal = typeof mealJsonStr === 'string' ? JSON.parse(mealJsonStr) : mealJsonStr;
    document.getElementById('mo_type').textContent = meal.type;
    document.getElementById('mo_name').textContent = meal.name;
    document.getElementById('mo_cal').textContent = meal.calories + ' kcal';
    document.getElementById('mo_pro').textContent = meal.protein;
    document.getElementById('mo_car').textContent = meal.carbs;
    document.getElementById('mo_fat').textContent = meal.fats;
    
    const ul = document.getElementById('mo_ingredients');
    ul.innerHTML = '';
    const matchedMap = {};
    (meal.usda_matched_details || []).forEach(md => {
      if (md && md.ingredient) {
        matchedMap[String(md.ingredient).toLowerCase().trim()] = md.usda_food || 'USDA Foundation';
      }
    });

    (meal.ingredients || []).forEach(ing => {
      const li = document.createElement('li');
      const key = String(ing).toLowerCase().trim();
      if (matchedMap[key]) {
        li.textContent = `${ing} (USDA Foundation: ${matchedMap[key]})`;
      } else {
        li.textContent = ing;
      }
      ul.appendChild(li);
    });

    const ol = document.getElementById('mo_instructions');
    showModal('mealOverviewModal');

    if (Array.isArray(meal.instructions) && meal.instructions.length > 0) {
      renderInstructionSteps(meal.instructions);
      return;
    }

    ol.innerHTML = `<li><span class="step-badge">…</span><span>Loading cooking instructions...</span></li>`;

    const verifiedList = (meal.usda_matched_details && meal.usda_matched_details.length > 0)
      ? meal.usda_matched_details.map(m => m.ingredient).filter(Boolean)
      : (meal.ingredients || []);

    try {
      const formData = new FormData();
      formData.append('action', 'get_cooking_instructions');
      formData.append('meal_name', meal.name);
      formData.append('ingredients', JSON.stringify(verifiedList));

      const res = await fetch(window.location.href, { method: 'POST', body: formData });
      const data = await res.json();

      if (data && Array.isArray(data.instructions) && data.instructions.length > 0) {
        meal.instructions = data.instructions;
        renderInstructionSteps(data.instructions);
      } else {
        ol.innerHTML = `<li>No instructions available for this meal.</li>`;
      }
    } catch (err) {
      ol.innerHTML = `<li>Network error while loading instructions.</li>`;
    }

  } catch(e) { 
    alert("Error loading meal instructions."); 
  }
}

document.querySelectorAll('.btn-instruction').forEach(btn => {
  btn.addEventListener('click', function() {
    const rawMeal = this.getAttribute('data-meal');
    if (rawMeal) openMealOverview(rawMeal);
  });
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

document.querySelectorAll('.toggle-day').forEach(button => {
  button.addEventListener('click', () => {
    const meals = button.closest('.day').querySelector('.meals');
    const expanded = !meals.classList.contains('collapsed');
    meals.classList.toggle('collapsed', expanded);
    button.textContent = expanded ? 'Expand' : 'Collapse';
  });
});

let currentTargetDay = null;
let currentTargetMeal = null;

async function fetchAlternatives(btn, dayIdx, mealIdx, mealType, cals) {
  const container = document.getElementById('altContent');
  const originalText = btn.innerHTML;
  btn.innerHTML = '⏳...';
  btn.disabled = true;

  if(window.innerWidth <= 1100) document.getElementById('alternativesPanel').scrollIntoView({ behavior: 'smooth' });

  container.innerHTML = `<div class="empty-state">Generating and verifying 3 alternative options...</div>`;
  
  currentTargetDay = dayIdx;
  currentTargetMeal = mealIdx;

  const dietVal = document.getElementById('sys_diet') ? document.getElementById('sys_diet').value : 'None';
  const allergyVal = document.getElementById('sys_allergies') ? document.getElementById('sys_allergies').value : 'None';

  const formData = new FormData();
  formData.append('action', 'get_alternatives');
  formData.append('meal_type', mealType);
  formData.append('calories', cals);
  formData.append('diet_type', dietVal);
  formData.append('allergies', allergyVal);

  try {
    const res = await fetch(window.location.href, { method: 'POST', body: formData });
    const data = await res.json();
    
    if(data.success && data.alternatives && data.alternatives.length > 0) {
      container.innerHTML = `<p>Here are your options for Day ${dayIdx + 1} ${mealType}:</p>`;
      data.alternatives.forEach((altMeal) => {
        const card = document.createElement('div');
        card.className = 'alt-card';

        const h4 = document.createElement('h4');
        h4.textContent = altMeal.name;

        const p = document.createElement('p');
        const badgeText = altMeal.usda_verified ? ' · ✓ USDA Foundation' : '';
        p.textContent = `🔥 ${altMeal.calories} cal | 🍗 Pro: ${altMeal.protein} | 🌾 Carbs: ${altMeal.carbs}${badgeText}`;

        const selectBtn = document.createElement('button');
        selectBtn.type = 'button';
        selectBtn.className = 'btn-select-alt';
        selectBtn.textContent = '✓ Select This Meal';
        selectBtn.addEventListener('click', function() {
          selectAlternative(altMeal, selectBtn);
        });

        card.appendChild(h4);
        card.appendChild(p);
        card.appendChild(selectBtn);
        container.appendChild(card);
      });
    } else {
      container.innerHTML = `<div class="empty-state">Failed to generate alternatives.</div>`;
    }
  } catch(e) {
    container.innerHTML = `<div class="empty-state">Network Error.</div>`;
  }
  
  btn.innerHTML = originalText;
  btn.disabled = false;
}

document.querySelectorAll('.btn-alts').forEach(btn => {
  btn.addEventListener('click', function() {
    fetchAlternatives(
      this,
      parseInt(this.getAttribute('data-day-idx'), 10),
      parseInt(this.getAttribute('data-meal-idx'), 10),
      this.getAttribute('data-meal-type'),
      parseInt(this.getAttribute('data-calories'), 10)
    );
  });
});

async function selectAlternative(mealObj, btnElement) {
  if (currentTargetDay === null || currentTargetMeal === null) return;
  btnElement.textContent = '⏳ Saving...';
  btnElement.disabled = true;

  const formData = new FormData();
  formData.append('action', 'replace_meal');
  formData.append('day_index', currentTargetDay);
  formData.append('meal_index', currentTargetMeal);
  formData.append('new_meal', JSON.stringify(mealObj));

  try {
    const res = await fetch(window.location.href, { method: 'POST', body: formData });
    const data = await res.json();
    
    if(data.success && data.meal) {
      const article = document.getElementById(`article_meal_${currentTargetDay}_${currentTargetMeal}`);
      article.querySelector('.m-name').textContent = data.meal.name;
      article.querySelector('.meal-cal').textContent = `🔥 ${data.meal.calories} cal`;
      article.querySelector('.m-pro').textContent = data.meal.protein;
      article.querySelector('.m-car').textContent = data.meal.carbs;
      article.querySelector('.m-fat').textContent = data.meal.fats;

      if (data.avg_calories) {
        const avgEl = document.getElementById('summaryAvgCal');
        if (avgEl) avgEl.textContent = `${data.avg_calories} kcal`;
      }
      
      const ingredientsDiv = article.querySelector('.ingredients');
      ingredientsDiv.innerHTML = '';
      const matchedSet = new Set(
        (data.meal.usda_matched_details || []).map(m => String(m.ingredient || '').toLowerCase().trim())
      );
      (data.meal.ingredients || []).forEach(i => {
        const span = document.createElement('span');
        const isV = matchedSet.has(String(i).toLowerCase().trim());
        span.className = isV ? 'ingredient verified-ing' : 'ingredient';
        span.textContent = isV ? `${i} ✓` : i;
        ingredientsDiv.appendChild(span);
      });
      
      const instructionBtn = article.querySelector('.btn-instruction');
      if (instructionBtn) {
        instructionBtn.setAttribute('data-meal', JSON.stringify(data.meal));
      }
      
      document.getElementById('altContent').innerHTML = `
        <div class="empty-state">
          Meal successfully updated and verified! Select another meal for more alternatives.
        </div>`;
    } else {
      alert('Failed to replace meal.');
      btnElement.textContent = '✓ Select This Meal';
      btnElement.disabled = false;
    }
  } catch(e) {
    alert('Network error while saving.');
    btnElement.textContent = '✓ Select This Meal';
    btnElement.disabled = false;
  }
}
</script>
</body>
</html>
```[cite: 13]

Kumpleto na iyan mula `<?php` hanggang `</html>`[cite: 13]. Gusto mo bang i-paste rin ang `dashboard.php` mo para i-sync natin ang Progress Monitor goal niya nang buo?