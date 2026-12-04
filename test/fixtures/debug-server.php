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
$text = "First line\nSecond line";
$toolScenario = in_array($scenario, ['retry', 'limit', 'business', 'task', 'internal', 'binding', 'named', 'serialize', 'two-errors', 'invalid-json'], true);
// Finite fixture: even a broken round limit cannot hang the test suite.
if (str_starts_with($scenario, 'finish-')) {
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
        $status = match ($scenario) {
            'finish-partial' => 'partial',
            'finish-blocked' => 'blocked',
            default => 'completed',
        };
        $text = json_encode([
            'status' => $status, 'summary' => 'Task report',
            'blockers' => $status === 'completed' ? [] : ['Missing input'],
        ], JSON_THROW_ON_ERROR);
        $phase = 'final_answer';
    } elseif ($scenario === 'finish-invalid' && $round === 0) {
        $text = '{"status":"completed","summary":"Invalid","blockers":["Missing input"]}';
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
$body = ['id' => 'r_' . $round, 'status' => 'completed', 'output' => $output];
if ($scenario !== 'no-usage') {
    $body['usage'] = ['input_tokens' => 10, 'output_tokens' => 2, 'total_tokens' => 12];
}
if ($request['stream'] ?? false) {
    header('Content-Type: text/event-stream');
    foreach (str_split($text, 3) as $delta) {
        echo 'data: ' . json_encode(['type' => 'response.output_text.delta', 'delta' => $delta]) . "\n\n";
        flush();
    }
    echo 'data: ' . json_encode(['type' => 'response.completed', 'response' => $body]) . "\n\n";
} else {
    header('Content-Type: application/json');
    echo json_encode($body);
}
