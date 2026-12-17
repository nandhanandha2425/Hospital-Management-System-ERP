<?php

use App\Logging\RedactSensitiveData;
use App\Logging\UseRedaction;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Monolog\Level;
use Monolog\LogRecord;

function redactRecord(string $message, array $context = [], array $extra = []): LogRecord
{
    return (new RedactSensitiveData)(new LogRecord(new DateTimeImmutable, 'test', Level::Info, $message, $context, $extra));
}

beforeEach(function () {
    $this->logFile = sys_get_temp_dir().'/redaction-'.uniqid().'.log';
    config([
        'logging.default' => 'single',
        'logging.channels.single.path' => $this->logFile,
        'logging.channels.single.level' => 'debug',
    ]);
    Log::forgetChannel('single');
});

afterEach(function () {
    Log::forgetChannel('single');
    @unlink($this->logFile);
});

it('registers the redaction tap on every configured log channel', function () {
    $channels = collect(config('logging.channels'))->except('emergency'); // emergency logger is built without taps

    expect($channels)->not->toBeEmpty();
    $missing = $channels->reject(fn (array $config) => in_array(UseRedaction::class, $config['tap'] ?? [], true));

    expect($missing->keys()->all())->toBe([]);
});

it('scrubs a synthetic name, mobile and email from the written log line', function () {
    Log::info('Registered patient Synthetic Ramaswamy, mobile +91 98765 43210, email synthetic.patient@example.test, aadhaar 2345 6789 0123', [ // phi-scan:ignore synthetic fixture
        'patient_id' => 41,
        'first_name' => 'Synthetic',
        'last_name' => 'Ramaswamy',
        'mobile' => '9876543210',
        'nested' => ['email' => 'synthetic.patient@example.test', 'diagnosis' => 'Synthetic dx', 'uhid' => 'BR1-000041'],
        'comment' => 'call back on 09876543210',
    ]);

    $line = file_get_contents($this->logFile);

    expect($line)->not->toContain('9876543210')
        ->and($line)->not->toContain('98765 43210')
        ->and($line)->not->toContain('synthetic.patient@example.test')
        ->and($line)->not->toContain('2345 6789 0123')
        ->and($line)->not->toContain('"Synthetic"')
        ->and($line)->not->toContain('Ramaswamy"')
        ->and($line)->not->toContain('Synthetic dx')
        ->and($line)->toContain('[MOBILE]')
        ->and($line)->toContain('[EMAIL]')
        ->and($line)->toContain('[AADHAAR]')
        ->and($line)->toContain('"patient_id":41')
        ->and($line)->toContain('BR1-000041')
        ->and($line)->toContain('"first_name":"[REDACTED]"');
});

it('redacts sensitive context keys in any naming style', function (string $key) {
    $record = redactRecord('x', [$key => 'secret-value']);

    expect($record->context[$key])->toBe('[REDACTED]');
})->with([
    'name', 'first_name', 'last_name', 'patientName', 'guardian_mobile', 'phone', 'email', 'dob', 'date_of_birth',
    'address', 'aadhaar', 'abha_number', 'notes', 'diagnosis', 'chief_complaint', 'password',
    'password_confirmation', 'api_token', '_token', 'remember_token',
]);

it('leaves safe keys and identifiers alone', function () {
    $record = redactRecord('Order 1234 for patient 42 took 15ms', [
        'patient_id' => 42, 'uhid' => 'BR1-000042', 'ip_address' => '10.0.0.1', 'filename' => 'report.pdf', 'count' => 3,
    ]);

    expect($record->message)->toBe('Order 1234 for patient 42 took 15ms')
        ->and($record->context)->toBe([
            'patient_id' => 42, 'uhid' => 'BR1-000042', 'ip_address' => '10.0.0.1', 'filename' => 'report.pdf', 'count' => 3,
        ]);
});

it('masks Indian mobile numbers, emails and aadhaar numbers in message text', function (string $input, string $expected) {
    expect(redactRecord($input)->message)->toBe($expected);
})->with([
    ['call 9876543210 now', 'call [MOBILE] now'],
    ['call +919876543210', 'call [MOBILE]'],
    ['call +91 98765 43210', 'call [MOBILE]'],
    ['call +91-9876543210', 'call [MOBILE]'],
    ['call 09876543210', 'call [MOBILE]'],
    ['call 6123456789', 'call [MOBILE]'],
    ['not a mobile 5123456789', 'not a mobile 5123456789'],
    ['epoch 1765793000', 'epoch 1765793000'],
    ['mail a.b+c@example.co.in today', 'mail [EMAIL] today'],
    ['id 234567890123', 'id [AADHAAR]'], // phi-scan:ignore synthetic fixture
    ['id 2345-6789-0123', 'id [AADHAAR]'], // phi-scan:ignore synthetic fixture
    ['long 12345678901234 stays', 'long 12345678901234 stays'],
]);

it('scrubs extra (shared context) as well as context', function () {
    $record = redactRecord('x', [], ['mobile' => '9876543210', 'request_id' => 'abc']);

    expect($record->extra)->toBe(['mobile' => '[REDACTED]', 'request_id' => 'abc']);
});

it('serialises models passed as context without their personal fields', function () {
    $user = User::factory()->make(['name' => 'Synthetic Person', 'email' => 'synthetic@example.test']);

    Log::warning('user context', ['user' => $user]);

    $line = file_get_contents($this->logFile);
    expect($line)->not->toContain('Synthetic Person')->and($line)->not->toContain('synthetic@example.test');
});

it('strips bound values from database exceptions before they are written', function () {
    try {
        DB::table('users')->insert(['name' => 'Synthetic Person', 'email' => 'dup@example.test', 'password' => 'x']);
        DB::table('users')->insert(['name' => 'Synthetic Person', 'email' => 'dup@example.test', 'password' => 'x']);
    } catch (QueryException $e) {
        report($e);
    }

    $line = file_get_contents($this->logFile);
    expect($line)->toContain(DB::connection()->getDriverName() === 'mysql' ? 'Duplicate entry' : 'UNIQUE constraint failed')
        ->and($line)->not->toContain('Synthetic Person')
        ->and($line)->not->toContain('dup@example.test');
});

it('never writes request input when an exception is reported during a request', function () {
    Route::post('/_test/explode', fn () => throw new RuntimeException('boom'))->middleware('web');

    $this->post('/_test/explode', [
        'first_name' => 'Synthetic',
        'complaint' => 'Synthetic chest pain',
        'mobile' => '9876543210',
    ])->assertServerError();

    $line = file_get_contents($this->logFile);
    expect($line)->toContain('boom')
        ->and($line)->not->toContain('chest pain')
        ->and($line)->not->toContain('9876543210');
});
