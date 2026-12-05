<?php

declare(strict_types=1);

// Deterministic Responses API fixture; never forwards requests to an external API.
$request = json_decode(file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
$scenario = explode('/', trim($_SERVER['REQUEST_URI'], '/'))[0];
$round = isset($request['previous_response_id']) ? (int) substr($request['previous_response_id'], 2) + 1 : 0;
if ($scenario === 'transport') {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['error' => ['message' => 'fixture authentication failure']]);
    return;
}
$output = [];
$status = 'completed';
$incompleteReason = null;
$text = "First line\nSecond line";
$toolScenario = in_array($scenario, ['retry', 'limit', 'business', 'task', 'internal', 'binding', 'named', 'serialize', 'two-errors', 'invalid-json'], true);
// Finite fixture: even a broken round limit cannot hang the test suite.
if (str_starts_with($scenario, 'rewind-')) {
    $require = static function (bool $valid, string $message): void {
        if (!$valid) {
            http_response_code(400);
            echo json_encode(['error' => ['message' => $message]]);
            exit;
        }
    };
    $input = $request['input'] ?? [];
    $require(is_array($input), 'Expected request items');
    $markers = array_values(array_filter($input, static fn (array $item): bool =>
        ($item['role'] ?? null) === 'developer'
        && str_starts_with($item['content'][0]['text'] ?? '', 'Context checkpoint: ')
    ));
    $choice = $request['tool_choice'] ?? null;
    $toolNames = match (true) {
        is_array($choice) && ($choice['type'] ?? null) === 'allowed_tools' => array_column($choice['tools'], 'name'),
        $choice === 'none' => [],
        default => array_column($request['tools'] ?? [], 'name'),
    };
    $hasRewind = in_array('context_rewind', $toolNames, true);
    $format = $request['text']['format']['name'] ?? null;
    $round = 0;
    $final = '{"summary":"Rewind completed."}';
    $text = $final;
    $phase = 'final_answer';

    if (in_array($scenario, ['rewind-disabled', 'rewind-text'], true)) {
        $require(!$hasRewind && $markers === [], 'Inactive runtime must not add tool or markers');
        $require(
            $scenario === 'rewind-disabled' ? $format === 'TaskResultType' : $format === null,
            'Unexpected run mode',
        );
        if ($scenario === 'rewind-text') {
            $text = 'ready';
        }
    } else {
        $require($hasRewind && $format === 'TaskResultType', 'Rewind requires task mode and tool');
        $require(count($markers) === 1, 'Expected exactly one checkpoint marker');
        $require(
            preg_match('/^Context checkpoint: C([1-9][0-9]*)$/D', $markers[0]['content'][0]['text'], $m) === 1,
            'Invalid checkpoint marker',
        );
        $round = (int) $m[1] - 1;
        $limit = match ($scenario) {
            'rewind-errors' => 5,
            'rewind-unlimited' => 6,
            default => 3,
        };
        $require($round <= $limit, 'Fixture safety limit reached');
        $parent = $request['previous_response_id'] ?? null;
        $rootParent = $scenario === 'rewind-resumed' ? 'r_prior' : null;
        $callOutputs = array_values(array_filter($input, static fn (array $item): bool =>
            ($item['type'] ?? null) === 'function_call_output'
        ));
        $summaries = array_values(array_filter($input, static fn (array $item): bool =>
            ($item['role'] ?? null) === 'assistant'
        ));
        $summary = 'Two operations succeeded. Continue without repeating them.';
        $addCall = static function (string $name, string $callId, array $args) use (&$output, &$text): void {
            $output[] = [
                'type' => 'function_call',
                'name' => $name,
                'call_id' => $callId,
                'arguments' => json_encode($args, JSON_THROW_ON_ERROR),
            ];
            $text = '';
        };
        $checkOutput = static function (string $callId, string $expected) use ($require, $callOutputs): void {
            $require(count($callOutputs) === 1
                && ($callOutputs[0]['call_id'] ?? null) === $callId
                && ($callOutputs[0]['output'] ?? null) === $expected, 'Wrong retained tool output: ' . $callId);
        };
        $checkError = static function (string $callId, string $message) use ($require, $callOutputs): void {
            $error = json_decode($callOutputs[0]['output'] ?? '', true);
            $require(count($callOutputs) === 1 && ($callOutputs[0]['call_id'] ?? null) === $callId
                && ($error['ok'] ?? null) === false
                && str_contains($error['error']['message'] ?? '', $message), 'Wrong rewind error: ' . $callId);
        };
        $checkSummary = static function (string $checkpoint, string $expected) use ($require, $summaries): void {
            $require(count($summaries) === 1
                && ($summaries[0]['phase'] ?? null) === 'commentary'
                && ($summaries[0]['content'] ?? null) === 'Context rewind to ' . $checkpoint
                    . ". Results of discarded work (external changes remain):\n" . $expected,
                'Missing or invalid rewind summary');
        };

        if ($scenario === 'rewind-unlimited') {
            $require($parent === null && $callOutputs === []
                && str_contains(json_encode($input), 'Original rewind task.'),
                'Unlimited rewind must retain the root task');
            if ($round > 0) {
                $checkSummary('C1', 'Completed batch ' . $round . '.');
            }
            if ($round < 6) {
                $addCall('context_rewind', 'rewind_' . $round, [
                    'checkpoint' => 'C1',
                    'summary' => 'Completed batch ' . ($round + 1) . '.',
                ]);
            }
        } elseif ($round === 0) {
            $require($parent === $rootParent && $callOutputs === [] && $summaries === []
                && str_contains(json_encode($input), 'Original rewind task.'), 'Initial task input missing');
            $addCall('sample', 'sample_1', ['value' => 1]);
        } elseif ($round === 1) {
            $require($parent === 'r_0', 'First follow-up has wrong parent');
            $checkOutput('sample_1', '1');
            if ($scenario === 'rewind-errors') {
                $addCall('context_rewind', 'rewind_unknown', ['checkpoint' => 'C99', 'summary' => 'Unknown.']);
            } else {
                $addCall('sample', 'sample_2', ['value' => 2]);
            }
        } elseif ($round === 2) {
            $require($parent === 'r_1', 'Second follow-up has wrong parent');
            if ($scenario === 'rewind-errors') {
                $checkError('rewind_unknown', 'C99');
                $addCall('context_rewind', 'rewind_valid', [
                    'checkpoint' => 'task_start', 'summary' => 'One operation succeeded.',
                ]);
            } else {
                $checkOutput('sample_2', '2');
                $addCall('context_rewind', 'rewind_valid', [
                    'checkpoint' => $scenario === 'rewind-middle' ? 'C2' : 'task_start',
                    'summary' => $summary,
                ]);
            }
        } elseif ($round === 3) {
            if ($scenario === 'rewind-middle') {
                $require($parent === 'r_0', 'Intermediate rewind must use the earlier response ID');
                $checkOutput('sample_1', '1');
                $checkSummary('C2', $summary);
            } else {
                $require($parent === $rootParent && $callOutputs === []
                    && str_contains(json_encode($input), 'Original rewind task.'),
                    'Root rewind must preserve original task and omit abandoned call IDs');
                $checkSummary('C1', $scenario === 'rewind-errors' ? 'One operation succeeded.' : $summary);
            }
            if ($scenario === 'rewind-errors') {
                $addCall('context_rewind', 'rewind_abandoned', [
                    'checkpoint' => 'C2', 'summary' => 'Abandoned.',
                ]);
            } elseif ($scenario === 'rewind-limit') {
                $addCall('sample', 'sample_limit', ['value' => 3]);
            }
        } elseif ($round === 4) {
            $require($parent === 'r_3', 'Rejected rewind must continue current branch');
            $checkError('rewind_abandoned', 'not on the active path');
            $addCall('context_rewind', 'rewind_limit', ['checkpoint' => 'C1', 'summary' => 'Limit.']);
        } elseif ($round === 5) {
            $require($parent === 'r_4', 'Limit failure must continue current branch');
            $checkError('rewind_limit', 'limit (1) reached');
        }
    }
} elseif (str_starts_with($scenario, 'output-limit')) {
    $parent = $request['previous_response_id'] ?? null;
    $retry = str_contains($request['instructions'] ?? '', 'The previous response hit the output token limit;');
    $expectedCalls = match ($round) {
        0 => [],
        1 => ['call_0'],
        2 => ['call_1'],
        default => ['invalid'],
    };
    $inputs = array_values(array_filter(
        $request['input'] ?? [],
        static fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output',
    ));
    if ($round > 2 || $parent !== ($round === 0 ? null : 'r_' . ($round - 1))
        || array_column($inputs, 'call_id') !== $expectedCalls
        || array_column($inputs, 'output') !== ($round === 0 ? [] : [(string) $round])
        || ($request['max_output_tokens'] ?? null) !== 128
        || ($request['text']['format']['name'] ?? null) !== 'TaskResultType'
        || !str_contains($request['instructions'] ?? '', 'split large edits across responses')) {
        http_response_code(400);
        echo '{"error":{"message":"Wrong output-limit recovery request"}}';
        return;
    }
    $text = '';
    if ($scenario !== 'output-limit' || ($round < 2 && !$retry)) {
        $status = 'incomplete';
        $incompleteReason = $scenario === 'output-limit-filter' ? 'content_filter' : 'max_output_tokens';
        if ($scenario !== 'output-limit-exhausted') {
            // Ein formal gültiger und ein abgeschnittener Call: beide dürfen nie laufen.
            $output[] = ['type' => 'function_call', 'name' => 'sample', 'call_id' => 'discard_1', 'arguments' => '{"value":99}'];
            $output[] = ['type' => 'function_call', 'name' => 'sample', 'call_id' => 'discard_2', 'arguments' => '{"value":'];
        }
    } elseif ($round < 2) {
        $output[] = [
            'type' => 'function_call', 'name' => 'sample', 'call_id' => 'call_' . $round,
            'arguments' => json_encode(['value' => $round + 1], JSON_THROW_ON_ERROR),
        ];
    } else {
        $text = '{"summary":"Task report"}';
        $phase = 'final_answer';
    }
} elseif (str_starts_with($scenario, 'finish-')) {
    $limit = match ($scenario) {
        'finish-complete', 'finish-missing' => 3,
        'finish-repeat' => 7,
        'finish-batch-ordered', 'finish-invalid' => 1,
        'finish-batch-exclusive', 'finish-batch-error', 'finish-batch-result-error' => 2,
        default => 0,
    };
    $errorBatch = in_array($scenario, ['finish-batch-error', 'finish-batch-result-error'], true);
    $parallel = $errorBatch || in_array($scenario, ['finish-complete', 'finish-repeat', 'finish-batch-ordered'], true)
        || ($scenario === 'finish-batch-exclusive' && $round === 0);
    if ($round > $limit || ($request['parallel_tool_calls'] ?? null) !== $parallel
        || ($request['text']['format']['name'] ?? null) !== 'TaskResultType'
        || ($request['text']['format']['strict'] ?? null) !== true
        || in_array('finish_task', array_column($request['tool_choice']['tools'] ?? $request['tools'] ?? [], 'name'), true)) {
        http_response_code(400);
        echo '{"error":{"message":"Unexpected task request"}}';
        return;
    }
    $finishRound = match ($scenario) {
        'finish-complete' => 3,
        'finish-missing', 'finish-repeat' => -2,
        'finish-batch-ordered', 'finish-invalid' => 1,
        'finish-batch-exclusive', 'finish-batch-error', 'finish-batch-result-error' => 2,
        default => 0,
    };
    $phase = 'commentary';
    $text = 'Work in progress ' . $round;
    if (($scenario === 'finish-batch-ordered' || $errorBatch) && $round === 1) {
        $input = $request['input'] ?? [];
        if (array_column($input, 'call_id') !== ['move_1', 'edit_2', 'delete_3']
            || array_column($input, 'type') !== array_fill(0, 3, 'function_call_output')
            || ($input[0]['output'] ?? null) !== '1') {
            http_response_code(400);
            echo '{"error":{"message":"Ordered batch outputs missing"}}';
            return;
        }
        if ($errorBatch) {
            $error = json_decode($input[1]['output'], true);
            $skipped = json_decode($input[2]['output'], true);
            if (($error['ok'] ?? null) !== false
                || ($skipped['ok'] ?? null) !== false
                || ($skipped['status'] ?? null) !== 'skipped'
                || ($skipped['failed_call_id'] ?? null) !== 'edit_2'
                || ($skipped['failed_tool'] ?? null) !== 'edit') {
                http_response_code(400);
                echo '{"error":{"message":"Batch failure and skipped call must be reported"}}';
                return;
            }
        } elseif (array_column($input, 'output') !== ['1', '2', '3']) {
            http_response_code(400);
            echo '{"error":{"message":"Ordered callbacks did not complete"}}';
            return;
        }
    }
    if ($errorBatch && $round === 2) {
        $input = $request['input'] ?? [];
        if (array_column($input, 'call_id') !== ['edit_retry', 'delete_retry']
            || array_column($input, 'output') !== ['4', '3']) {
            http_response_code(400);
            echo '{"error":{"message":"Retry must complete only the failed and skipped calls"}}';
            return;
        }
    }
    if ($scenario === 'finish-batch-exclusive' && $round === 1) {
        $input = $request['input'] ?? [];
        if (array_column($input, 'call_id') !== ['read_1', 'write_2']
            || array_column($input, 'type') !== ['function_call_output', 'function_call_output']
            || array_map(static fn (array $item): mixed => json_decode($item['output'], true)['ok'] ?? null, $input) !== [false, false]) {
            http_response_code(400);
            echo '{"error":{"message":"Mixed batch must be rejected before executing callbacks"}}';
            return;
        }
    }
    if ($scenario === 'finish-batch-exclusive' && $round === 2) {
        if (($request['input'][0]['call_id'] ?? null) !== 'write_retry'
            || ($request['input'][0]['output'] ?? null) !== '2') {
            http_response_code(400);
            echo '{"error":{"message":"Single-call retry result missing"}}';
            return;
        }
    }
    if ($round === $finishRound) {
        $text = json_encode([
            'summary' => $scenario === 'finish-question'
                ? 'Missing input: please supply the source.' : 'Task report',
        ], JSON_THROW_ON_ERROR);
        $phase = 'final_answer';
    } elseif ($scenario === 'finish-invalid' && $round === 0) {
        $text = '{"status":"blocked","summary":"Invalid","blockers":["Missing input"]}';
        $phase = 'final_answer';
    } elseif (($scenario === 'finish-batch-ordered' || $errorBatch) && $round === 0) {
        $output[] = ['type' => 'function_call', 'name' => 'move', 'call_id' => 'move_1', 'arguments' => '{"value":1}'];
        $output[] = ['type' => 'function_call', 'name' => 'edit', 'call_id' => 'edit_2', 'arguments' => '{"value":2}'];
        $output[] = ['type' => 'function_call', 'name' => 'delete', 'call_id' => 'delete_3', 'arguments' => '{"value":3}'];
        $text = '';
    } elseif ($errorBatch && $round === 1) {
        $output[] = ['type' => 'function_call', 'name' => 'edit', 'call_id' => 'edit_retry', 'arguments' => '{"value":4}'];
        $output[] = ['type' => 'function_call', 'name' => 'delete', 'call_id' => 'delete_retry', 'arguments' => '{"value":3}'];
        $text = '';
    } elseif ($scenario === 'finish-batch-exclusive' && $round === 0) {
        $output[] = ['type' => 'function_call', 'name' => 'sample', 'call_id' => 'read_1', 'arguments' => '{"value":1}'];
        $output[] = ['type' => 'function_call', 'name' => 'mutate', 'call_id' => 'write_2', 'arguments' => '{"value":2}'];
        $text = '';
    } elseif ($scenario === 'finish-batch-exclusive' && $round === 1) {
        $output[] = ['type' => 'function_call', 'name' => 'mutate', 'call_id' => 'write_retry', 'arguments' => '{"value":2}'];
        $text = '';
    } elseif (($scenario === 'finish-complete' && $round === 1)
        || ($scenario === 'finish-repeat' && $round % 2 === 0)) {
        $output[] = ['type' => 'function_call', 'name' => 'sample', 'call_id' => 'call_' . $round, 'arguments' => '{"value":1}'];
        $text = '';
    }
} elseif ($toolScenario && ($round === 0 || ($scenario === 'limit' && $round < 8))) {
    $args = match ($scenario) {
        'retry', 'limit', 'two-errors' => '{"value":0}',
        'invalid-json' => '{bad-json',
        'binding' => '{"value":[]}',
        'named' => '{"unknown":1}',
        default => '{"value":1}',
    };
    $output[] = ['type' => 'function_call', 'name' => 'sample', 'call_id' => 'call_' . $round, 'arguments' => $args];
    if ($scenario === 'two-errors') {
        $output[] = ['type' => 'function_call', 'name' => 'sample', 'call_id' => 'call_second', 'arguments' => '{"value":0}'];
    }
    $text = '';
} elseif (in_array($scenario, ['retry', 'binding', 'named'], true) && $round === 1) {
    $output[] = ['type' => 'function_call', 'name' => 'sample', 'call_id' => 'call_1', 'arguments' => '{"value":7}'];
    $text = '';
} elseif ($scenario === 'image') {
    if ($request['stream'] ?? false) {
        http_response_code(400);
        echo '{"error":{"message":"Images must not stream"}}';
        return;
    }
    $output[] = ['type' => 'image_generation_call', 'result' => base64_encode('image-bytes')];
    $text = '';
} elseif ($scenario === 'struct' || $scenario === 'array') {
    $text = $scenario === 'struct' ? '{"value":7}' : '{"items":[{"value":7}]}';
} elseif ($scenario === 'invalid-struct') {
    $text = '{bad-json';
} elseif ($scenario === 'mode') {
    $text = ($request['stream'] ?? false) ? 'stream' : 'json';
} elseif ($scenario === 'file') {
    if ($round === 0) {
        $output[] = [
            'type' => 'function_call', 'name' => 'write_files', 'call_id' => 'file_0',
            'arguments' => json_encode(['files' => [
                ['filename' => 'targetFile1', 'edits' => [['search' => null, 'replacement' => 'updated']]],
            ]]),
        ];
        $text = '';
    }
}
if ($text !== '') {
    $output[] = [
        'type' => 'message',
        ...(isset($phase) ? ['role' => 'assistant', 'phase' => $phase] : []),
        'content' => [['type' => 'output_text', 'text' => $text]],
    ];
}
$body = ['id' => ($status === 'completed' ? 'r_' : 'discarded_') . $round, 'status' => $status, 'output' => $output];
if ($incompleteReason !== null) {
    $body['incomplete_details'] = ['reason' => $incompleteReason];
}
if ($scenario !== 'no-usage') {
    $body['usage'] = ['input_tokens' => 10, 'output_tokens' => 2, 'total_tokens' => 12];
}
if ($request['stream'] ?? false) {
    header('Content-Type: text/event-stream');
    foreach (str_split($text, 3) as $delta) {
        echo 'data: ' . json_encode(['type' => 'response.output_text.delta', 'delta' => $delta]) . "\n\n";
        flush();
    }
    echo 'data: ' . json_encode(['type' => 'response.' . $status, 'response' => $body]) . "\n\n";
} else {
    header('Content-Type: application/json');
    echo json_encode($body);
}
