<?php

namespace Tests\Feature;

use DOMDocument;
use DOMXPath;
use RuntimeException;
use Tests\Support\StaffSetupTestCase;

/**
 * OWNER-OVERVIEW over real HTTP and MariaDB with synthetic rows: the overview panels read the Owner's own Finance, HR summary
 * and complaint sources, tell zero and "none yet" apart, never show a complaint's text or sender, keep every other panel
 * when one source fails, and every link they offer opens for the Owner.
 */
class OwnerOverviewHttpTest extends StaffSetupTestCase
{
    private const SUBJECT = 'موضوع شكوى اصطناعي للنظرة العامة';

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $this->database->table('employee_complaint_submitters')->delete();
            $this->database->table('employee_complaints')->delete();
            $this->database->table('attendance_day_summaries')->delete();
        }
        parent::tearDown();
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new DOMXPath($document);
    }

    private function figure(DOMXPath $xpath, string $key): array
    {
        $figure = $xpath->query('//*[@data-owner-panel-figure="'.$key.'"]')->item(0);
        $this->assertNotNull($figure, $key);

        return [$figure->getAttribute('data-owner-panel-state'), trim($xpath->query('./dd', $figure)->item(0)?->textContent ?? '')];
    }

    private function complaint(string $reference, string $status): void
    {
        $now = $this->database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $taken = $status === 'submitted' ? [] : ['acknowledged_at' => $now, 'acknowledged_by_user_id' => $this->staff['id'], 'assignee_user_id' => $this->staff['id'], 'assigned_at' => $now];
        $id = (int) $this->database->table('employee_complaints')->insertGetId(['reference' => $reference, 'category' => 'conduct', 'identity_mode' => 'identified',
            'identified_user_id' => $this->staff['id'], 'subject' => self::SUBJECT, 'body' => 'نص اصطناعي', 'status' => $status, 'submitted_at' => $now, 'updated_at' => $now] + $taken);
        $this->database->table('employee_complaint_submitters')->insert(['complaint_id' => $id, 'submitter_user_id' => $this->staff['id'], 'idempotency_key' => bin2hex(random_bytes(16))]);
    }

    public function test_panels_read_the_owner_sources_and_every_offered_link_opens(): void
    {
        $this->activeStaff('employee');
        $this->database->table('users')->where('id', $this->staff['id'])->update([
            'display_name_ar' => 'اسم مُبلّغ اصطناعي لا يظهر في اللوحة',
            'display_name_en' => 'Synthetic Complaint Submitter',
        ]);
        $this->signInHttp();

        // Nothing saved, sent or submitted yet: "none yet" and a real zero, never "unavailable".
        $xpath = $this->xpath($this->httpRequest('/owner?lang=en')->assertOk()->assertSee('data-owner-finance-panel="ready"', false)
            ->assertSee('data-finance-daily-headline="none"', false)->getContent());
        $this->assertSame(['count', '0'], $this->figure($xpath, 'hr.complaints'));
        $this->assertSame('text', $this->figure($xpath, 'hr.summary')[0]);
        $this->assertStringContainsString(__('owner_overview.cards.summary_none', [], 'en'), $this->figure($xpath, 'hr.summary')[1]);
        $this->assertSame('count', $this->figure($xpath, 'hr.on_duty')[0]);

        $this->complaint('CMP-SYNTHE2345', 'submitted');
        $this->complaint('CMP-TAKEN23456', 'acknowledged');
        $now = $this->database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $this->database->table('attendance_day_summaries')->insert(['requested_by_user_id' => $this->staff['id'], 'idempotency_key' => bin2hex(random_bytes(16)),
            'work_date' => '2026-12-05', 'captured_at' => $now, 'on_duty_count' => 2, 'people_count' => 3, 'payload_json' => '{}', 'payload_sha256' => hash('sha256', '{}'),
            'delivery_state' => 'pending', 'created_at' => $now]);

        $response = $this->httpRequest('/owner?lang=ar')->assertOk();
        $xpath = $this->xpath($response->getContent());
        // Only complaints HR has not taken yet; the count is all the overview carries.
        $this->assertSame(['count', '1'], $this->figure($xpath, 'hr.complaints'));
        $this->assertStringContainsString('2026-12-05', $this->figure($xpath, 'hr.summary')[1]);
        $staff = $this->database->table('users')->where('id', $this->staff['id'])->first(['display_name_ar', 'display_name_en', 'account_code']);
        foreach ([self::SUBJECT, 'CMP-SYNTHE2345', 'CMP-TAKEN23456', $staff->display_name_ar, $staff->display_name_en, $staff->account_code] as $private) {
            $response->assertDontSee($private, false);
        }
        // Read-only: nothing on the overview posts to Finance, HR or complaints.
        $this->assertSame(0, $xpath->query('//main//form[@method="post"]')->length);
        $response->assertDontSee('/staff/finance', false);

        foreach ([
            'visa' => route('owner.page', ['page' => 'visa', 'lang' => 'ar']),
            'reservations' => route('owner.page', ['page' => 'reservations', 'lang' => 'ar']),
            'hr' => route('owner.hr.summaries.index', ['lang' => 'ar']),
        ] as $card => $destination) {
            $cardLinks = $xpath->query('//*[@data-owner-panel="'.$card.'"]//a');
            $this->assertSame(1, $cardLinks->length, $card);
            $this->assertSame($destination, $cardLinks->item(0)->getAttribute('href'));
        }
        $links = [];
        foreach (iterator_to_array($xpath->query('//*[@data-owner-finance-panel]//a | //*[@data-owner-panel]//a | //*[@data-owner-quick-access]//a | //a[@data-owner-attention]')) as $link) {
            $parts = parse_url($link->getAttribute('href'));
            $links[$parts['path'].(isset($parts['query']) ? '?'.$parts['query'] : '')] = true;
        }
        foreach (array_keys($links) as $path) {
            $this->httpRequest($path)->assertOk();
        }
        // The Finance menu's second entry lands on the latest saves of the read-only Finance page.
        $this->httpRequest('/owner/finance-reports?lang=ar')->assertOk()->assertSee('id="owner-finance-daily-recent-title"', false)
            ->assertSee('data-owner-nav-group="finance"', false);
        $this->httpRequest('/owner/hr/complaints?lang=ar&status=submitted')->assertOk()->assertSee('CMP-SYNTHE2345')->assertDontSee('CMP-TAKEN23456');
    }

    public function test_one_failed_source_reads_as_unavailable_without_hiding_the_others(): void
    {
        $this->activeStaff('employee');
        $this->signInHttp();
        $armed = true;
        $this->database->beforeExecuting(function (string $sql) use (&$armed): void {
            if ($armed && str_contains($sql, 'from `employee_complaints`')) {
                $armed = false;
                throw new RuntimeException('Injected complaint failure with private payload');
            }
        });
        $response = $this->httpRequest('/owner?lang=en')->assertOk()->assertSee('data-executive-dashboard="ready"', false)
            ->assertDontSee('Injected complaint failure')->assertDontSee('private payload');
        $xpath = $this->xpath($response->getContent());
        $this->assertFalse($armed);
        $this->assertSame('unavailable', $this->figure($xpath, 'hr.complaints')[0]);
        $this->assertSame('text', $this->figure($xpath, 'hr.summary')[0]);
        $this->assertSame('count', $this->figure($xpath, 'visa.new')[0]);
        $response->assertSee('data-owner-finance-panel="ready"', false);
        $this->assertSame(['count', '0'], $this->figure($this->xpath($this->httpRequest('/owner?lang=en')->assertOk()->getContent()), 'hr.complaints'));
    }
}
