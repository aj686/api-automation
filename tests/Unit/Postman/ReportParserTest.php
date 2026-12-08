<?php

namespace Tests\Unit\Postman;

use App\Enums\RunStatus;
use App\Services\Postman\ParsedReport;
use App\Services\Postman\ReportParser;
use App\Services\Redactor;
use PHPUnit\Framework\TestCase;

/**
 * Against reports captured from Postman CLI 1.71.0 by scripts/verify-postman-cli.sh.
 */
class ReportParserTest extends TestCase
{
    private function fixture(string $case): string
    {
        return file_get_contents(__DIR__.'/../../fixtures/postman/'.$case.'.report.json');
    }

    private function parse(string $case, int $exit, array $secrets = ['YOUR_API_KEY']): ParsedReport
    {
        return (new ReportParser)->parse($this->fixture($case), $exit, new Redactor($secrets));
    }

    public function test_pass(): void
    {
        $report = $this->parse('pass', 0);

        $this->assertSame(RunStatus::Pass, $report->status);
        $this->assertSame([1, 2, 2, 0], [$report->totalRequests, $report->totalAssertions, $report->passedAssertions, $report->failedAssertions]);
        $this->assertCount(2, $report->results);
        $this->assertSame([
            'position' => 0, 'request_index' => 0, 'item_name' => 'Health', 'method' => 'GET',
            'url' => 'http://nginx/up?api_key=********', 'response_code' => 200,
            'response_time_ms' => $report->results[0]['response_time_ms'],
            'assertion' => 'status is 200', 'passed' => true, 'error_message' => null,
        ], $report->results[0]);
    }

    public function test_the_secret_in_the_url_is_redacted_everywhere(): void
    {
        foreach (['pass' => 0, 'fail' => 1, 'scripterror' => 1] as $case => $exit) {
            $this->assertStringContainsString('YOUR_API_KEY', $this->fixture($case), "fixture {$case} carries the secret");
            $report = $this->parse($case, $exit);
            // Everywhere except the UI-only copy, which is stored encrypted (D-045).
            $shown = [...get_object_vars($report), 'requests' => array_map(fn ($r) => array_diff_key($r, ['revealed' => true]), $report->requests)];
            $this->assertStringNotContainsString('YOUR_API_KEY', json_encode($shown), $case);
            $this->assertStringContainsString('YOUR_API_KEY', $report->requests[0]['revealed']['url'], $case);
        }
    }

    public function test_a_credential_named_query_value_is_masked_even_when_unknown(): void
    {
        $report = $this->parse('pass', 0, secrets: []);

        $this->assertSame('http://nginx/up?api_key=********', $report->results[0]['url']);
    }

    public function test_failed_assertion_is_fail_with_the_message(): void
    {
        $report = $this->parse('fail', 1);

        $this->assertSame(RunStatus::Fail, $report->status);
        $this->assertNull($report->errorCode);
        $this->assertSame([2, 3, 2, 1], [$report->totalRequests, $report->totalAssertions, $report->passedAssertions, $report->failedAssertions]);

        $failed = array_values(array_filter($report->results, fn ($r) => ! $r['passed']));
        $this->assertCount(1, $failed);
        $this->assertSame('expects 201', $failed[0]['assertion']);
        $this->assertSame('expected response to have status code 201 but got 200', $failed[0]['error_message']);
    }

    public function test_an_expected_404_passes(): void
    {
        $row = collect($this->parse('fail', 1)->results)->firstWhere('item_name', 'Missing');

        $this->assertSame(404, $row['response_code']);
        $this->assertTrue($row['passed']);
    }

    public function test_unreachable_host_is_error_not_fail(): void
    {
        $report = $this->parse('unreachable', 1);

        $this->assertSame(RunStatus::Error, $report->status);
        $this->assertSame('request_error', $report->errorCode);
        $this->assertSame('Nowhere: getaddrinfo ENOTFOUND does-not-exist.invalid', $report->errorMessage);
        $this->assertNull($report->results[0]['response_code']);
    }

    public function test_request_timeout_is_error(): void
    {
        $report = $this->parse('requesttimeout', 1);

        $this->assertSame(RunStatus::Error, $report->status);
        $this->assertSame('request_error', $report->errorCode);
        $this->assertStringContainsString('ETIMEDOUT', $report->errorMessage);
    }

    public function test_script_error_is_error(): void
    {
        $report = $this->parse('scripterror', 1);

        $this->assertSame(RunStatus::Error, $report->status);
        $this->assertSame('script_error', $report->errorCode);
        $this->assertSame('Health: undefinedFunction is not defined', $report->errorMessage);
        $this->assertSame(0, $report->totalAssertions);
        $this->assertFalse($report->results[0]['passed']);
    }

    public function test_no_tests_passes_with_zero_assertions(): void
    {
        $report = $this->parse('notests', 0);

        $this->assertSame(RunStatus::Pass, $report->status);
        $this->assertSame(0, $report->totalAssertions);
        $this->assertCount(1, $report->results);
        $this->assertNull($report->results[0]['assertion']);
    }

    public function test_an_http_error_without_tests_fails(): void
    {
        // The notests capture, answered with 401 instead of 200 (D-044).
        $data = json_decode($this->fixture('notests'), true);
        $data['run']['executions'][0]['response']['code'] = 401;
        $data['run']['executions'][0]['response']['status'] = 'Unauthorized';

        foreach ([0, 1] as $exit) {
            $report = (new ReportParser)->parse(json_encode($data), $exit, new Redactor([]));

            $this->assertSame(RunStatus::Fail, $report->status);
            $this->assertNull($report->errorCode);
            $this->assertSame(0, $report->totalAssertions);
            $this->assertNull($report->results[0]['assertion']);
            $this->assertFalse($report->results[0]['passed']);
            $this->assertSame('HTTP 401 Unauthorized — this request has no test', $report->results[0]['error_message']);
        }
    }

    public function test_exit_code_alone_never_passes_or_fails(): void
    {
        // Clean report, non-zero exit: something went wrong that the report does not show.
        $this->assertSame('unexpected_exit', $this->parse('pass', 1)->errorCode);
        // Failing report, zero exit (e.g. -x was used): still a FAIL.
        $this->assertSame(RunStatus::Fail, $this->parse('fail', 0)->status);
    }

    public function test_missing_or_unreadable_reports_are_errors_with_unknown_counts(): void
    {
        $parser = new ReportParser;

        foreach ([null => 'report_missing', '' => 'report_missing', '{not json' => 'report_invalid', '{"run":{}}' => 'report_invalid'] as $json => $code) {
            $report = $parser->parse($json === '' ? null : (string) $json, 1, new Redactor);
            $this->assertSame(RunStatus::Error, $report->status);
            $this->assertSame($code, $report->errorCode);
            $this->assertNull($report->totalAssertions, 'unknown, not zero');
        }
    }

    // ── Payloads (D-037): captured by scripts/verify-postman-cli.sh "payload" case ──

    /**
     * @return list<array<string, mixed>>
     */
    private function payloadRequests(int $maxBodyBytes = 65_536): array
    {
        return (new ReportParser($maxBodyBytes))->parse($this->fixture('payload'), 0, new Redactor(['YOUR_API_KEY']))->requests;
    }

    public function test_every_request_gets_its_payloads_and_results_point_to_it(): void
    {
        $report = (new ReportParser)->parse($this->fixture('payload'), 0, new Redactor(['YOUR_API_KEY']));

        $this->assertSame(['Create order', 'Form login', 'Logo'], array_column($report->requests, 'item_name'));
        $this->assertSame([0, 1, 2], array_column($report->requests, 'position'));
        $this->assertSame([0, 1, 2], array_column($report->results, 'request_index'));
    }

    public function test_request_body_headers_and_response_are_kept_and_redacted(): void
    {
        $create = $this->payloadRequests()[0];

        $this->assertSame('POST', $create['method']);
        $this->assertSame('{"order": 7, "note": "key ********"}', $create['request_body']);
        $headers = array_column($create['request_headers'], 'value', 'name');
        $this->assertSame('Bearer ********', $headers['Authorization']);
        $this->assertSame('********', $headers['X-Api-Key']);
        $this->assertSame('application/json', $headers['Content-Type']);
        $this->assertArrayNotHasKey('Postman-Token', $headers, 'noise header dropped');

        $this->assertSame(201, $create['response_code']);
        $this->assertSame('Created', $create['response_status']);
        $this->assertSame('application/json', $create['response_content_type']);
        $body = json_decode($create['response_body'], true);
        $this->assertSame(['order' => 7, 'note' => 'key ********'], $body['received']);
        $this->assertSame('********', $body['access_token'], 'unknown token caught by pattern');
        $responseHeaders = array_column($create['response_headers'], 'value', 'name');
        $this->assertSame('********', $responseHeaders['Set-Cookie']);
        $this->assertSame('abc-123', $responseHeaders['X-Request-Id']);
        $this->assertGreaterThan(0, $create['response_size']);
    }

    public function test_form_bodies_mask_credential_fields(): void
    {
        $form = $this->payloadRequests()[1];

        $this->assertSame('username=me&password=********', $form['request_body']);
        $this->assertStringContainsString('username=me&password=********', $form['response_body']);
    }

    public function test_binary_responses_are_not_stored(): void
    {
        $logo = $this->payloadRequests()[2];

        $this->assertTrue($logo['response_body_binary']);
        $this->assertNull($logo['response_body']);
        $this->assertSame('image/png', $logo['response_content_type']);
    }

    public function test_bodies_are_cut_at_the_limit(): void
    {
        $create = $this->payloadRequests(maxBodyBytes: 20)[0];

        $this->assertSame(20, strlen($create['request_body']));
        $this->assertTrue($create['request_body_truncated']);
        $this->assertTrue($create['response_body_truncated']);
    }

    public function test_no_raw_secret_anywhere_in_the_payloads(): void
    {
        $this->assertStringContainsString('YOUR_API_KEY', $this->fixture('payload'), 'the fixture carries it');
        // Everything except the UI-only `revealed` copy (stored encrypted, D-045).
        $masked = json_encode(array_map(fn ($r) => array_diff_key($r, ['revealed' => true]), $this->payloadRequests()));
        $this->assertStringNotContainsString('YOUR_API_KEY', $masked);
        $this->assertStringNotContainsString('YOUR_ACCESS_TOKEN_issued', $masked);
        $this->assertStringNotContainsString('YOUR_SESSION_COOKIE', $masked);
    }

    public function test_the_unmasked_copy_holds_only_the_fields_that_differ(): void
    {
        $create = $this->payloadRequests()[0];
        $revealed = $create['revealed'];

        $this->assertStringContainsString('YOUR_API_KEY', $revealed['request_body']);
        $headers = array_column($revealed['request_headers'], 'value', 'name');
        $this->assertStringStartsWith('Bearer ', $headers['Authorization']);
        $this->assertStringNotContainsString('********', $headers['Authorization']);
        $this->assertStringNotContainsString('********', json_decode($revealed['response_body'], true)['access_token']);
        $this->assertStringContainsString('YOUR_SESSION_COOKIE', json_encode($revealed['response_headers']));
        // Nothing to reveal → no copy.
        $this->assertNull($this->parse('notests', 0, [])->requests[0]['revealed']);
    }

    public function test_a_report_compacted_by_the_node_script_reads_the_same(): void
    {
        $raw = json_decode($this->fixture('payload'), true);
        foreach ($raw['run']['executions'] as &$execution) {
            $bytes = pack('C*', ...$execution['response']['stream']['data']);
            $binary = ! mb_check_encoding($bytes, 'UTF-8');
            unset($execution['response']['stream']);
            $execution['response'] += ['body' => $binary ? null : $bytes, 'bodyBytes' => strlen($bytes), 'bodyBinary' => $binary, 'bodyTruncated' => false];
        }

        $compacted = (new ReportParser)->parse(json_encode($raw), 0, new Redactor(['YOUR_API_KEY']))->requests;

        $this->assertSame($this->payloadRequests(), $compacted);
    }

    public function test_bail_reports_a_failed_assertion_as_fail_not_a_script_error(): void
    {
        $parsed = $this->parse('bail', 1);

        $this->assertSame(RunStatus::Fail, $parsed->status);
        $this->assertNull($parsed->errorCode);
        $this->assertSame([1, 2, 1], [$parsed->totalRequests, $parsed->totalAssertions, $parsed->failedAssertions], 'the CLI stopped after the first request');
    }
}
