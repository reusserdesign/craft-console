<?php

use App\Support\SecurityAudit;

function auditAdvisories(): array
{
    return [
        ['advisoryId' => 'A', 'title' => 'High one', 'affectedVersions' => '>=5.0.0,<5.12.3', 'severity' => 'high'],
        ['advisoryId' => 'B', 'title' => 'Critical one', 'affectedVersions' => '>=5.10.0,<5.12.6|>=4.0.0,<4.18.10', 'severity' => 'critical'],
        ['advisoryId' => 'C', 'title' => 'Unparseable', 'affectedVersions' => 'not a constraint', 'severity' => 'low'],
    ];
}

it('lists the advisories affecting a version, most serious first', function () {
    $audit = new SecurityAudit(auditAdvisories(), ['5.12.6', '5.12.4', '5.12.3', '5.12.1']);

    expect($audit->affecting('5.12.1')->pluck('id')->all())->toBe(['B', 'A'])
        ->and($audit->affecting('5.12.4')->pluck('id')->all())->toBe(['B'])
        ->and($audit->affecting('5.12.6'))->toBeEmpty()
        ->and($audit->affecting('^5.0'))->toBeEmpty();
});

it('finds the oldest release that fixes every advisory', function () {
    $audit = new SecurityAudit(auditAdvisories(), ['5.12.6', '5.12.4', '5.12.3', '6.0.0-beta.1', '5.12.1']);

    expect($audit->fixedIn('5.12.1'))->toBe('5.12.6')
        ->and((new SecurityAudit(auditAdvisories(), ['5.12.4']))->fixedIn('5.12.1'))->toBeNull();
});

it('summarizes an audit', function () {
    $audit = new SecurityAudit(auditAdvisories(), ['5.12.6', '5.12.1']);

    expect($audit->audit('5.12.1'))->toMatchArray(['version' => '5.12.1', 'severity' => 'critical', 'fixedInVersion' => '5.12.6'])
        ->and($audit->audit('5.12.6'))->toMatchArray(['advisories' => [], 'severity' => null, 'fixedInVersion' => null])
        ->and($audit->audit(null))->toBeNull();
});
