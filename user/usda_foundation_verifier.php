<?php
// usda_foundation_verifier.php

class UsdaFoundationVerifier
{
    private PDO $conn;
    private string $apiKey;
    private string $searchUrl = 'https://api.nal.usda.gov/fdc/v1/foods/search';
    private ?string $lastError = null;

    public function __construct(PDO $conn, ?string $apiKey = null)
    {
        $this->conn = $conn;
        $envKey = getenv('USDA_FDC_API_KEY');
        $this->apiKey = trim((string)($apiKey ?: ($envKey ?: (defined('USDA_FDC_API_KEY') ? USDA_FDC_API_KEY : 'DEMO_KEY'))));
    }

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    public function findFoundationFood(string $foodQuery): ?array
    {
        $this->lastError = null;
        $cleanQuery = $this->normalizeFoodQuery($foodQuery);
        if ($cleanQuery === '') {
            return null;
        }

        // 1. Check cache for normalized query
        $cached = $this->getCachedFood($cleanQuery);
        if ($cached !== null) {
            return $cached;
        }

        // 2. Try primary search, then simplified core-noun fallback if needed
        $candidates = array_values(array_unique(array_filter([
            $cleanQuery,
            $this->simplifyToCoreFood($cleanQuery)
        ])));

        foreach ($candidates as $queryCandidate) {
            $cachedAlt = $this->getCachedFood($queryCandidate);
            if ($cachedAlt !== null) {
                return $cachedAlt;
            }

            $apiResult = $this->queryUsdaFoundationApi($queryCandidate, $cleanQuery);
            if ($apiResult !== null) {
                return $apiResult;
            }
        }

        return null;
    }

    private function queryUsdaFoundationApi(string $apiQuery, string $cacheKeyQuery): ?array
    {
        $payload = [
            'query'      => $apiQuery,
            'dataType'   => ['Foundation'],
            'pageSize'   => 5,
            'pageNumber' => 1
        ];

        $endpoint = $this->searchUrl . '?api_key=' . urlencode($this->apiKey);

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Accept: application/json'
            ],
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_SSL_VERIFYPEER => false
        ]);

        $response = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        if ($response === false || $curlErr !== '') {
            $this->lastError = 'cURL error: ' . $curlErr;
            return null;
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            $this->lastError = 'USDA API HTTP ' . $httpCode;
            return null;
        }

        $decoded = json_decode($response, true);
        if (!is_array($decoded) || empty($decoded['foods']) || !is_array($decoded['foods'])) {
            $this->lastError = 'No Foundation foods returned for: ' . $apiQuery;
            return null;
        }

        $selectedFood = null;
        foreach ($decoded['foods'] as $foodItem) {
            if (($foodItem['dataType'] ?? '') === 'Foundation' && !empty($foodItem['foodNutrients'])) {
                $selectedFood = $foodItem;
                break;
            }
        }

        if ($selectedFood === null) {
            return null;
        }

        $parsed = $this->extractPer100gMacros($selectedFood, $cacheKeyQuery, $response);
        if ($parsed['fdc_id'] <= 0 || $parsed['calories_per_100g'] <= 0) {
            return null;
        }

        $this->saveCachedFood($parsed);
        return $parsed;
    }

    private function normalizeFoodQuery(string $raw): string
    {
        $s = strtolower(trim($raw));
        $s = preg_replace('/\b\d+(\.\d+)?\s*(g|kg|ml|oz|cups?|cup|tbsp|tsp|slices?|slice|pieces?|pcs?|cloves?|clove|medium|large|small)\b/i', ' ', $s);
        $s = preg_replace('/\([^)]*\)/', ' ', $s);
        $s = preg_replace('/[^a-z0-9\s-]/', ' ', $s);
        $s = preg_replace('/\s+/', ' ', trim($s));
        return $s;
    }

    private function simplifyToCoreFood(string $query): string
    {
        $stopWords = [
            'fresh', 'raw', 'cooked', 'boiled', 'steamed', 'grilled', 'baked',
            'roasted', 'fried', 'boneless', 'skinless', 'lean', 'chopped',
            'diced', 'sliced', 'whole', 'organic', 'unsweetened', 'low-fat', 'low fat'
        ];
        $words = preg_split('/\s+/', $query) ?: [];
        $filtered = [];
        foreach ($words as $w) {
            if ($w !== '' && !in_array($w, $stopWords, true)) {
                $filtered[] = $w;
            }
        }
        return trim(implode(' ', $filtered));
    }

    private function extractPer100gMacros(array $foodItem, string $cleanQuery, string $rawJson): array
    {
        $calories = 0.0;
        $protein  = 0.0;
        $carbs    = 0.0;
        $fat      = 0.0;

        foreach (($foodItem['foodNutrients'] ?? []) as $n) {
            $name   = strtolower(trim((string)($n['nutrientName'] ?? '')));
            $unit   = strtolower(trim((string)($n['unitName'] ?? '')));
            $number = (string)($n['nutrientNumber'] ?? '');
            $value  = isset($n['value']) ? (float)$n['value'] : 0.0;

            if (($number === '208' || $number === '1008' || str_contains($name, 'energy')) && $unit === 'kcal' && $calories === 0.0) {
                $calories = $value;
            }
            if (($number === '203' || $number === '1003' || ($name === 'protein' && $unit === 'g')) && $protein === 0.0) {
                $protein = $value;
            }
            if (($number === '205' || $number === '1005' || (str_contains($name, 'carbohydrate') && $unit === 'g')) && $carbs === 0.0) {
                $carbs = $value;
            }
            if (($number === '204' || $number === '1004' || (str_contains($name, 'total lipid') && $unit === 'g')) && $fat === 0.0) {
                $fat = $value;
            }
        }

        return [
            'fdc_id'            => (int)($foodItem['fdcId'] ?? 0),
            'search_query'      => $cleanQuery,
            'description'       => (string)($foodItem['description'] ?? $cleanQuery),
            'data_type'         => (string)($foodItem['dataType'] ?? 'Foundation'),
            'calories_per_100g' => round($calories, 2),
            'protein_per_100g'  => round($protein, 2),
            'carbs_per_100g'    => round($carbs, 2),
            'fat_per_100g'      => round($fat, 2),
            'raw_json'          => $rawJson
        ];
    }

    public function verifyMeal(array $meal): array
    {
        $structuredItems = $meal['ingredient_items'] ?? [];
        $rawIngredients  = $meal['ingredients'] ?? [];

        $itemsToCheck = [];
        if (is_array($structuredItems) && !empty($structuredItems)) {
            foreach ($structuredItems as $si) {
                $name  = (string)($si['name'] ?? '');
                $grams = isset($si['grams']) ? max(5.0, min(1000.0, (float)$si['grams'])) : 100.0;
                $disp  = (string)($si['display'] ?? ($grams . 'g ' . $name));
                if ($name !== '') {
                    $itemsToCheck[] = ['name' => $name, 'grams' => $grams, 'display' => $disp];
                }
            }
        } elseif (is_array($rawIngredients) && !empty($rawIngredients)) {
            foreach ($rawIngredients as $ingText) {
                $text  = (string)$ingText;
                $grams = $this->guessGramsFromText($text);
                $itemsToCheck[] = ['name' => $text, 'grams' => $grams, 'display' => $text];
            }
        }

        $verifiedCal = 0.0;
        $verifiedPro = 0.0;
        $verifiedCar = 0.0;
        $verifiedFat = 0.0;
        $matchedCount = 0;
        $matchedFoods = [];
        $unmatchedItems = [];

        foreach ($itemsToCheck as $ic) {
            $match = $this->findFoundationFood($ic['name']);
            if ($match !== null && $match['calories_per_100g'] > 0) {
                $factor = $ic['grams'] / 100.0;
                $verifiedCal += $match['calories_per_100g'] * $factor;
                $verifiedPro += $match['protein_per_100g'] * $factor;
                $verifiedCar += $match['carbs_per_100g'] * $factor;
                $verifiedFat += $match['fat_per_100g'] * $factor;
                $matchedCount++;
                $matchedFoods[] = [
                    'ingredient' => $ic['display'],
                    'grams'      => $ic['grams'],
                    'fdc_id'     => $match['fdc_id'],
                    'usda_food'  => $match['description'],
                    'calories'   => round($match['calories_per_100g'] * $factor, 1)
                ];
            } else {
                $unmatchedItems[] = $ic['display'];
            }
        }

        $totalChecked = count($itemsToCheck);
        $isVerified = ($matchedCount > 0);

        if ($isVerified) {
            $meal['calories'] = (int)round($verifiedCal);
            $meal['protein']  = round($verifiedPro, 1) . 'g';
            $meal['carbs']    = round($verifiedCar, 1) . 'g';
            $meal['fats']     = round($verifiedFat, 1) . 'g';
        }

        $meal['usda_verified']        = $isVerified;
        $meal['usda_dataset']         = 'USDA FoodData Central (Foundation)';
        $meal['usda_matched_count']   = $matchedCount;
        $meal['usda_total_checked']   = $totalChecked;
        $meal['usda_matched_details'] = $matchedFoods;
        $meal['usda_unmatched_items'] = $unmatchedItems;

        return $meal;
    }

    public function verifyMealPlan(array $plan): array
    {
        if (empty($plan['days']) || !is_array($plan['days'])) {
            return $plan;
        }

        $totalDays = count($plan['days']);
        $sumAllDaysCalories = 0.0;
        $verifiedMealsCount = 0;
        $totalMealsCount = 0;

        foreach ($plan['days'] as &$day) {
            $dayCalories = 0.0;
            if (!empty($day['meals']) && is_array($day['meals'])) {
                foreach ($day['meals'] as &$meal) {
                    $totalMealsCount++;
                    $meal = $this->verifyMeal($meal);
                    $dayCalories += (float)($meal['calories'] ?? 0);
                    if (!empty($meal['usda_verified'])) {
                        $verifiedMealsCount++;
                    }
                }
                unset($meal);
            }
            $day['verified_day_calories'] = (int)round($dayCalories);
            $sumAllDaysCalories += $dayCalories;
        }
        unset($day);

        if (!isset($plan['summary']) || !is_array($plan['summary'])) {
            $plan['summary'] = [];
        }

        if ($verifiedMealsCount > 0 && $totalDays > 0) {
            $plan['summary']['total_avg_calories'] = (int)round($sumAllDaysCalories / $totalDays);
        }

        $plan['summary']['verification_source'] = 'USDA FoodData Central (Foundation)';
        $plan['summary']['verified_meals']      = $verifiedMealsCount;
        $plan['summary']['total_meals']         = $totalMealsCount;

        return $plan;
    }

    private function guessGramsFromText(string $text): float
    {
        if (preg_match('/(\d+(?:\.\d+)?)\s*(g|grams?)\b/i', $text, $m)) {
            return max(5.0, min(1000.0, (float)$m[1]));
        }
        if (preg_match('/(\d+(?:\.\d+)?)\s*(kg)\b/i', $text, $m)) {
            return max(5.0, min(1000.0, (float)$m[1] * 1000.0));
        }
        if (preg_match('/(\d+(?:\.\d+)?)\s*(cups?|cup)\b/i', $text, $m)) {
            return max(10.0, min(1000.0, (float)$m[1] * 150.0));
        }
        if (preg_match('/(\d+(?:\.\d+)?)\s*(tbsp)\b/i', $text, $m)) {
            return max(5.0, min(200.0, (float)$m[1] * 15.0));
        }
        if (preg_match('/(\d+(?:\.\d+)?)\s*(tsp)\b/i', $text, $m)) {
            return max(2.0, min(100.0, (float)$m[1] * 5.0));
        }
        return 100.0;
    }

    private function getCachedFood(string $cleanQuery): ?array
    {
        $stmt = $this->conn->prepare(
            "SELECT fdc_id, search_query, description, data_type, calories_per_100g, protein_per_100g, carbs_per_100g, fat_per_100g
             FROM usda_foundation_foods
             WHERE search_query = ?
             LIMIT 1"
        );
        $stmt->execute([$cleanQuery]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }

        return [
            'fdc_id'            => (int)$row['fdc_id'],
            'search_query'      => (string)$row['search_query'],
            'description'       => (string)$row['description'],
            'data_type'         => (string)$row['data_type'],
            'calories_per_100g' => (float)$row['calories_per_100g'],
            'protein_per_100g'  => (float)$row['protein_per_100g'],
            'carbs_per_100g'    => (float)$row['carbs_per_100g'],
            'fat_per_100g'      => (float)$row['fat_per_100g'],
        ];
    }

    private function saveCachedFood(array $food): void
    {
        if (empty($food['fdc_id'])) {
            return;
        }

        $stmt = $this->conn->prepare(
            "INSERT INTO usda_foundation_foods
             (fdc_id, search_query, description, data_type, calories_per_100g, protein_per_100g, carbs_per_100g, fat_per_100g, raw_json)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (fdc_id) DO UPDATE SET
                description = EXCLUDED.description,
                calories_per_100g = EXCLUDED.calories_per_100g,
                protein_per_100g = EXCLUDED.protein_per_100g,
                carbs_per_100g = EXCLUDED.carbs_per_100g,
                fat_per_100g = EXCLUDED.fat_per_100g,
                raw_json = EXCLUDED.raw_json,
                updated_at = CURRENT_TIMESTAMP"
        );

        try {
            $stmt->execute([
                $food['fdc_id'],
                $food['search_query'],
                $food['description'],
                $food['data_type'],
                $food['calories_per_100g'],
                $food['protein_per_100g'],
                $food['carbs_per_100g'],
                $food['fat_per_100g'],
                $food['raw_json'] ?? null
            ]);
        } catch (PDOException $e) {
            // Ignore duplicate cache write errors
        }
    }
}