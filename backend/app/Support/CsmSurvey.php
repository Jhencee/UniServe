<?php
namespace App\Support;

use Illuminate\Http\Request;

/** ARTA MC 2022-005 / MC 2023-05 Annex A v2 response validation and scoring. */
final class CsmSurvey
{
    public const VERSION = 'arta-csm-2023-v2';

    public static function validate(Request $request): array
    {
        $cc1 = $request->input('cc1');
        $rules = [
            'clientType' => 'nullable|in:Citizen,Business,Government',
            'sex' => 'nullable|in:Male,Female',
            'age' => 'nullable|integer|min:1|max:120',
            'region' => 'nullable|string|max:100',
            'cc1' => 'required|integer|between:1,4',
            'cc2' => $cc1 == 4 ? 'nullable' : 'required|integer|between:1,5',
            'cc3' => $cc1 == 4 ? 'nullable' : 'required|integer|between:1,4',
            'sqd' => 'required|array|size:9',
            'suggestions' => 'nullable|string|max:1000',
            'email' => 'nullable|email|max:120',
        ];
        foreach (range(0, 8) as $number) $rules['sqd.'.$number] = 'required|in:1,2,3,4,5,na';
        $data = $request->validate($rules);
        abort_unless(array_diff(array_map('strval', range(0, 8)), array_map('strval', array_keys($data['sqd']))) === [], 422, 'Answer every SQD question.');
        $data['cc1'] = (int) $data['cc1'];
        if ($data['cc1'] === 4) {
            // Annex A directs respondents selecting CC1 option 4 to mark N/A for CC2/CC3.
            $data['cc2'] = 5;
            $data['cc3'] = 4;
        } else {
            $data['cc2'] = (int) $data['cc2'];
            $data['cc3'] = (int) $data['cc3'];
        }
        $normalizedSqd = [];
        foreach (range(0, 8) as $number) {
            $value = $data['sqd'][$number] ?? $data['sqd'][(string) $number] ?? null;
            $normalizedSqd[$number] = $value === 'na' ? 'na' : (int) $value;
        }
        $data['sqd'] = $normalizedSqd;
        return [
            'questionnaireVersion' => self::VERSION,
            'clientType' => $data['clientType'] ?? null,
            'sex' => $data['sex'] ?? null,
            'age' => isset($data['age']) ? (int) $data['age'] : null,
            'region' => trim((string) ($data['region'] ?? '')) ?: null,
            'cc1' => $data['cc1'], 'cc2' => $data['cc2'], 'cc3' => $data['cc3'],
            'sqd' => $data['sqd'],
            'suggestions' => trim((string) ($data['suggestions'] ?? '')) ?: null,
            'email' => strtolower(trim((string) ($data['email'] ?? ''))) ?: null,
        ];
    }

    /**
     * A stored response is counted only when it is a complete current-version questionnaire:
     * CC1-CC3 within their Annex A ranges and all nine SQD answers present as 1-5 or N/A.
     */
    public static function complete(array $feedback): bool
    {
        if (($feedback['questionnaireVersion'] ?? null) !== self::VERSION) return false;
        foreach (['cc1' => 4, 'cc2' => 5, 'cc3' => 4] as $field => $max) {
            $value = $feedback[$field] ?? null;
            if (!is_numeric($value) || (int) $value != $value || (int) $value < 1 || (int) $value > $max) return false;
        }
        $sqd = $feedback['sqd'] ?? null;
        if (!is_array($sqd)) return false;
        foreach (range(0, 8) as $number) {
            $value = $sqd[$number] ?? $sqd[(string) $number] ?? null;
            if ($value === 'na') continue;
            if (!is_numeric($value) || (int) $value != $value || (int) $value < 1 || (int) $value > 5) return false;
        }
        return true;
    }

    public static function summary(array $responses, array $transactions = []): array
    {
        // Count each original transaction once and drop incomplete or older-version submissions,
        // so every report that uses this summary applies the same response set.
        $accepted = [];
        $seenReferences = [];
        foreach ($responses as $response) {
            $f = $response['feedback'] ?? $response;
            if (!is_array($f) || !self::complete($f)) continue;
            $reference = (string) ($f['originalReference'] ?? $f['reference'] ?? '');
            if ($reference !== '') {
                if (isset($seenReferences[$reference])) continue;
                $seenReferences[$reference] = true;
            }
            $accepted[] = $response;
        }
        $responses = $accepted;
        $dimensions = [];
        foreach (range(0, 8) as $number) $dimensions[$number] = self::emptyScale();
        $charter = ['cc1' => array_fill(1, 4, 0), 'cc2' => array_fill(1, 5, 0), 'cc3' => array_fill(1, 4, 0)];
        $demographics = ['clientType' => [], 'sex' => [], 'age' => [], 'region' => []];
        $services = [];
        $overallAgree = 0; $overallValid = 0;
        foreach ($responses as $response) {
            $f = $response['feedback'] ?? $response;
            if (($f['questionnaireVersion'] ?? null) !== self::VERSION) continue;
            foreach ($demographics as $field => $_) {
                $value = trim((string) ($f[$field] ?? '')) ?: 'Not specified';
                $demographics[$field][$value] = ($demographics[$field][$value] ?? 0) + 1;
            }
            foreach (['cc1' => 4, 'cc2' => 5, 'cc3' => 4] as $field => $max) {
                $value = (int) ($f[$field] ?? 0);
                if ($value >= 1 && $value <= $max) $charter[$field][$value]++;
            }
            foreach (range(0, 8) as $number) {
                $value = $f['sqd'][$number] ?? $f['sqd'][(string) $number] ?? null;
                if (!is_numeric($value) || (int) $value < 1 || (int) $value > 5) {
                    if ($value === 'na') $dimensions[$number]['na']++;
                    continue;
                }
                $value = (int) $value;
                $dimensions[$number]['counts'][$value]++;
                $dimensions[$number]['valid']++;
                if ($value >= 4) $dimensions[$number]['agree']++;
                if ($number > 0) {
                    $overallValid++;
                    if ($value >= 4) $overallAgree++;
                }
            }
            $key = (string) ($f['serviceKey'] ?? $f['service'] ?? '');
            if ($key !== '') {
                $services[$key] ??= ['serviceKey' => $key, 'service' => $f['service'] ?? $key, 'responses' => 0, 'agree' => 0, 'valid' => 0];
                $services[$key]['responses']++;
                foreach (range(1, 8) as $number) {
                    $value = $f['sqd'][$number] ?? null;
                    if (is_numeric($value) && (int) $value >= 1 && (int) $value <= 5) {
                        $services[$key]['valid']++;
                        if ((int) $value >= 4) $services[$key]['agree']++;
                    }
                }
            }
        }
        foreach ($transactions as $transaction) {
            if (is_array($transaction)) {
                $key = (string) ($transaction['serviceKey'] ?? '');
                if ($key === '') continue;
                $services[$key] ??= ['serviceKey' => $key, 'service' => $transaction['service'] ?? $key, 'responses' => 0, 'agree' => 0, 'valid' => 0];
                $services[$key]['service'] = $services[$key]['service'] ?: ($transaction['service'] ?? $key);
                $services[$key]['completedTransactions'] = ($services[$key]['completedTransactions'] ?? 0) + 1;
            } else {
                $key = (string) $transaction;
                if ($key !== '') $services[$key] ??= ['serviceKey' => $key, 'service' => $key, 'responses' => 0, 'agree' => 0, 'valid' => 0, 'completedTransactions' => 0];
                if ($key !== '') $services[$key]['completedTransactions']++;
            }
        }
        foreach ($services as $key => &$service) {
            $service['completedTransactions'] = (int) ($service['completedTransactions'] ?? $transactions[$key] ?? 0);
            $service['responseRate'] = $service['completedTransactions']
                ? round($service['responses'] / $service['completedTransactions'] * 100, 2) : null;
            $service['overallScore'] = $service['valid'] ? round($service['agree'] / $service['valid'] * 100, 2) : null;
        }
        unset($service);
        foreach ($dimensions as &$dimension) {
            $dimension['score'] = $dimension['valid'] ? round($dimension['agree'] / $dimension['valid'] * 100, 2) : null;
        }
        unset($dimension);
        $overallScore = $overallValid ? round($overallAgree / $overallValid * 100, 2) : null;
        $rating = $overallScore === null ? null : ($overallScore < 60 ? 'Poor' : ($overallScore < 80 ? 'Fair' : ($overallScore < 90 ? 'Satisfactory' : ($overallScore < 95 ? 'Very Satisfactory' : 'Outstanding'))));
        $completedTransactions = count($transactions);
        return [
            'questionnaireVersion' => self::VERSION,
            'responses' => count(array_filter($responses, static fn ($r) => (($r['feedback']['questionnaireVersion'] ?? $r['questionnaireVersion'] ?? null) === self::VERSION))),
            'overallScore' => $overallScore,
            'overallRating' => $rating,
            'overallValidAnswers' => $overallValid,
            'overallAgreeAnswers' => $overallAgree,
            'eligibleCompletedTransactions' => $completedTransactions,
            'responseRate' => $completedTransactions ? round(count(array_filter($responses, static fn ($r) => (($r['feedback']['questionnaireVersion'] ?? $r['questionnaireVersion'] ?? null) === self::VERSION))) / $completedTransactions * 100, 2) : null,
            'citizenCharter' => $charter,
            'dimensions' => $dimensions,
            'demographics' => $demographics,
            'services' => array_values($services),
        ];
    }

    private static function emptyScale(): array
    {
        return ['counts' => array_fill(1, 5, 0), 'valid' => 0, 'agree' => 0, 'na' => 0, 'score' => null];
    }
}
