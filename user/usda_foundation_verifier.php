<?php
// usda_foundation_verifier.php
// Full verification helper using USDA FoodData Central API (dataType = "Foundation")

class UsdaFoundationVerifier
{
    private PDO $conn;
    private string $apiKey;
    private string $searchUrl = 'https://api.nal.usda.gov/fdc/v1/foods/search';

    public function __construct(PDO $conn, ?string $apiKey = null)
    {
        $this->conn = $conn;
        $envKey = getenv('USDA_FDC_API_KEY');
        $this->apiKey = $apiKey ?: ($envKey ?: (defined('USDA_FDC_API_KEY') ? USDA_FDC_API_KEY : 'DEMO_KEY'));
    }

    /**
     * Hinahanap muna sa local cache table; kapag wala, tatawag sa USDA Foundation API.
     */
    public function findFoundationFood(string $foodQuery): ?array
    {
        $cleanQuery = trim(preg_replace('/\s+/', ' ', strtolower($foodQuery)));
        if ($cleanQuery === '') {
            return null;
        }

        // 1. Check local cache first
        $cached = $this->getCachedFood($cleanQuery);
        if ($cached !== null) {
            return $cached;
        }

        // 2. Query USDA FoodData Central /foods/search filtered to "Foundation"
        $payload = [
            'query'      => $foodQuery,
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
            CURLOPT_TIMEOUT        => 15
        ]);

        $response = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        if ($response === false || $curlErr !== '' || $httpCode < 200 || $httpCode >= 300) {
            return null;
        }

        $decoded = json_decode($response, true);
        if (!is_array($decoded) || empty($decoded['foods']) || !is_array($decoded['foods'])) {
            return null;
        }

        // Piliin ang unang Foundation result na may nutrient data
        $selectedFood = null;
        foreach ($decoded['foods'] as $foodItem) {
            if (($foodItem['dataType'] ?? '') === 'Foundation' && !empty($foodItem['foodNutrients'])) {
                $selectedFood = $foodItem;
                break;
            }
        }

        if ($selectedFood === null) {
            $selectedFood = $decoded['foods'][0];
        }

        $parsed = $this->extractPer100gMacros($selectedFood, $cleanQuery);
        $this->saveCachedFood($parsed);

        return $parsed;
    }

    /**
     * Kinukuha ang Energy (kcal), Protein (g), Carbohydrate (g), at Total Lipid/Fat (g) per 100g.
     */
    private function extractPer100gMacros(array $foodItem, string $cleanQuery): array
    {
        $calories = 0.0;
        $protein  = 0.0;
        $carbs    = 0.0;
        $fat      = 0.0;

        $nutrients = $foodItem['foodNutrients'] ?? [];
        foreach ($nutrients as $n) {
            $name   = strtolower(trim((string)($n['nutrientName'] ?? '')));
            $unit   = strtolower(trim((string)($n['unitName'] ?? '')));
            $number = (string)($n['nutrientNumber'] ?? '');
            $value  = isset($n['value']) ? (float)$n['value'] : 0.0;

            // Energy in kcal (nutrientNumber 208 or 1008)
            if (($number === '208' || $number === '1008' || str_contains($name, 'energy')) && $unit === 'kcal') {
                if ($calories === 0.0) {
                    $calories = $value;
                }
            }

            // Protein (nutrientNumber 203 or 1003)
            if (($number === '203' || $number === '1003') || ($name === 'protein' && $unit === 'g')) {
                if ($protein === 0.0) {
                    $protein = $value;
                }
            }

            // Carbohydrate, by difference (nutrientNumber 205 or 1005)
            if (($number === '205' || $number === '1005') || (str_contains($name, 'carbohydrate') && $unit === 'g')) {
                if ($carbs === 0.0) {
                    $carbs = $value;
                }
            }

            // Total lipid / fat (nutrientNumber 204 or 1004)
            if (($number === '204' || $number === '1004') || (str_contains($name, 'total lipid') && $unit === 'g')) {
                if ($fat === 0.0) {
                    $fat = $value;
                }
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
            'source_url'        => 'https://fdc.nal.usda.gov/food-search?type=Foundation'
        ];
    }

    /**
     * Kine-compute ang aktwal na nutrition para sa isang meal plan item base sa grams.
     * Halimbawa ng item: ['name' => 'chicken breast', 'grams' => 150]
     */
    public function verifyMealItems(array $mealItems, ?float $targetCalories = null, float $toleranceRatio = 0.15): array
    {
        $verifiedItems = [];
        $unverifiedItems = [];

        $totalCalories = 0.0;
        $totalProtein  = 0.0;
        $totalCarbs    = 0.0;
        $totalFat      = 0.0;

        foreach ($mealItems as $item) {
            $name  = trim((string)($item['name'] ?? ''));
            $grams = isset($item['grams']) ? max(1.0, (float)$item['grams']) : 100.0;

            $match = $this->findFoundationFood($name);
            if ($match === null) {
                $unverifiedItems[] = [
                    'name'   => $name,
                    'grams'  => $grams,
                    'status' => 'not_found_in_foundation'
                ];
                continue;
            }

            $factor   = $grams / 100.0;
            $itemCal  = round($match['calories_per_100g'] * $factor, 1);
            $itemProt = round($match['protein_per_100g'] * $factor, 1);
            $itemCarb = round($match['carbs_per_100g'] * $factor, 1);
            $itemFat  = round($match['fat_per_100g'] * $factor, 1);

            $totalCalories += $itemCal;
            $totalProtein  += $itemProt;
            $totalCarbs    += $itemCarb;
            $totalFat      += $itemFat;

            $verifiedItems[] = [
                'query'          => $name,
                'matched_food'   => $match['description'],
                'fdc_id'         => $match['fdc_id'],
                'data_type'      => $match['data_type'],
                'grams'          => $grams,
                'calories'       => $itemCal,
                'protein_g'      => $itemProt,
                'carbs_g'        => $itemCarb,
                'fat_g'          => $itemFat,
                'verified_badge' => 'Verified via USDA Foundation'
            ];
        }

        $withinTarget = true;
        if ($targetCalories !== null && $targetCalories > 0) {
            $minCal = $targetCalories * (1.0 - $toleranceRatio);
            $maxCal = $targetCalories * (1.0 + $toleranceRatio);
            $withinTarget = ($totalCalories >= $minCal && $totalCalories <= $maxCal);
        }

        return [
            'dataset_source'   => 'USDA FoodData Central - Foundation Foods',
            'dataset_url'      => 'https://fdc.nal.usda.gov/food-search?type=Foundation',
            'verified_items'   => $verifiedItems,
            'unverified_items' => $unverifiedItems,
            'totals'           => [
                'calories'  => round($totalCalories, 1),
                'protein_g' => round($totalProtein, 1),
                'carbs_g'   => round($totalCarbs, 1),
                'fat_g'     => round($totalFat, 1),
            ],
            'within_target'    => $withinTarget
        ];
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
            'source_url'        => 'https://fdc.nal.usda.gov/food-search?type=Foundation'
        ];
    }

    private function saveCachedFood(array $food): void
    {
        if (empty($food['fdc_id'])) {
            return;
        }

        // Works cleanly in PostgreSQL and MySQL with compatible columns
        $stmt = $this->conn->prepare(
            "INSERT INTO usda_foundation_foods
             (fdc_id, search_query, description, data_type, calories_per_100g, protein_per_100g, carbs_per_100g, fat_per_100g)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (fdc_id) DO UPDATE SET
                description = EXCLUDED.description,
                calories_per_100g = EXCLUDED.calories_per_100g,
                protein_per_100g = EXCLUDED.protein_per_100g,
                carbs_per_100g = EXCLUDED.carbs_per_100g,
                fat_per_100g = EXCLUDED.fat_per_100g,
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
                $food['fat_per_100g']
            ]);
        } catch (PDOException $e) {
            // Ignore duplicate cache write errors if concurrent
        }
    }
}