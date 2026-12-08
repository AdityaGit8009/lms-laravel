<?php

declare(strict_types=1);

// Generate a public preview with the existing reporting code and synthetic data.
$project = realpath($argv[1] ?? dirname(__DIR__));
if ($project === false || !is_file($project . '/vendor/autoload.php')) {
    throw new RuntimeException('Install Composer dependencies in the application checkout first.');
}

foreach ([
    'APP_ENV' => 'testing',
    'DB_CONNECTION' => 'sqlite',
    'DB_DATABASE' => ':memory:',
    'DB_URL' => '',
    'CACHE_STORE' => 'array',
    'SESSION_DRIVER' => 'array',
    'MAIL_MAILER' => 'array',
    'QUEUE_CONNECTION' => 'sync',
    'PAO_DISABLE' => '1',
] as $name => $value) {
    putenv("$name=$value");
    $_ENV[$name] = $_SERVER[$name] = $value;
}

require $project . '/vendor/autoload.php';
$app = require $project . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'Preview export failed: ' . $error::class . "\n");
    exit(1);
});
if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:'
    || config('database.connections.sqlite.url') || config('app.env') !== 'testing') {
    throw new RuntimeException('Preview generation requires an isolated SQLite in-memory database.');
}
if ($kernel->call('migrate', ['--force' => true]) !== 0) {
    throw new RuntimeException('Preview migrations failed.');
}


use App\Http\Controllers\Admin\AdminFeedbackController;
use App\Models\FeedbackForm;
use App\Models\Student;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

$form = FeedbackForm::create([
    'public_key' => (string) Str::uuid(),
    'title' => 'Learning session review',
    'form_status' => 'open',
    'questions_json' => [
        ['text' => 'What helped?', 'type' => 'short_answer', 'required' => true],
        ['text' => 'What should improve?', 'type' => 'short_answer'],
    ],
]);
$cases = [];

foreach ([
    ['Learner 01', 'Live coding practice', 'More time for exercises'],
    ['Learner 02', 'Peer feedback', 'Clearer examples before the assignment'],
    ['Learner 03', 'Step-by-step demonstrations', 'An optional revision session'],
] as $index => [$learner, $helped, $improve]) {
    $email = 'learner-' . ($index + 1) . '@example.test';
    $password = bin2hex(random_bytes(24));
    $user = User::create([
        'name' => $learner, 'email' => $email, 'password' => $password,
        'role' => 'student', 'approval_status' => 'Approved',
    ]);
    $student = Student::create([
        'stu_name' => $learner, 'stu_email' => $email, 'stu_mobile' => '000000000' . ($index + 1),
        'stu_regid' => 'DEMO-' . ($index + 1), 'stu_college' => 'Demo college',
        'stu_course' => 1, 'stu_course_year' => '1', 'stu_branch' => 1, 'stu_password' => $password,
        'stu_gender' => 'Other', 'stu_pro' => 1, 'stu_session' => 1,
    ]);
    $form->responses()->create([
        'student_id' => $student->getKey(), 'user_id' => $user->getKey(), 'student_name' => $learner,
        'answers_json' => [
            ['question' => 'What helped?', 'type' => 'short_answer', 'value' => $helped],
            ['question' => 'What should improve?', 'type' => 'short_answer', 'value' => $improve],
        ],
    ]);

    $result = (new AdminFeedbackController())->studentResponse(Request::create('/', 'POST', [
        'form_id' => $form->getKey(), 'student_id' => $student->getKey(),
    ]))->getData(true);
    if (!$result['success']) {
        throw new RuntimeException('The staff response lookup did not find the synthetic response.');
    }
    $rows = array_map(
        static fn (array $answer): array => [$answer['question'], $answer['value']],
        $result['data']['answers'],
    );
    $cases[] = [
        'name' => $result['data']['student']['name'],
        'summary' => 'Inspect the answers attached to this sample learner’s session review.',
        'metrics' => [['Feedback form', $form->title], ['Questions answered', count($rows)], ['Response', 'Submitted']],
        'columns' => ['Question', 'Recorded answer'],
        'rows' => $rows,
    ];
}

file_put_contents(
    dirname(__DIR__) . '/preview/report.json',
    json_encode(['cases' => $cases], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL,
);
