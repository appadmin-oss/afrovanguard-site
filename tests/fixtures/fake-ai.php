<?php
/**
 * tests/fixtures/fake-ai.php — an OpenAI-wire chat endpoint that answers as Groq does for a retired
 * model. tests/aimodels.test.php serves it with php -S. A base URL ending in /gone120 also calls
 * openai/gpt-oss-120b gone, so the test sees a model learned as gone at run time.
 */
declare(strict_types=1);
header('Content-Type: application/json');
$in = json_decode((string) file_get_contents('php://input'), true) ?: [];
$model = (string) ($in['model'] ?? '');
$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
file_put_contents(sys_get_temp_dir() . '/av-fake-ai.log', $model . "\n", FILE_APPEND);
if ($model === 'llama-3.3-70b-versatile') {
    http_response_code(400);
    echo json_encode(['error' => ['message' => 'The model `llama-3.3-70b-versatile` has been decommissioned and is no longer supported.', 'code' => 'model_decommissioned']]);
    exit;
}
if ($model === 'openai/gpt-oss-120b' && str_contains($path, '/gone120')) {
    http_response_code(404);
    echo json_encode(['error' => ['message' => 'The model `openai/gpt-oss-120b` does not exist or you do not have access to it.', 'code' => 'model_not_found']]);
    exit;
}
if (str_contains($path, '/busy')) {
    http_response_code(503);
    echo json_encode(['error' => ['message' => 'Service unavailable.']]);
    exit;
}
echo json_encode(['choices' => [['message' => ['content' => 'ok from ' . $model]]], 'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 3]]);
