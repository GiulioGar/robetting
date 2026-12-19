<?php

namespace Tests\Unit;

use App\Services\Matches\AbsenceReasonLabel;
use PHPUnit\Framework\TestCase;

class AbsenceReasonLabelTest extends TestCase
{
    public function test_suspensions_are_grouped_apart(): void
    {
        foreach (['Red Card' => 'Espulsione', 'Yellow Cards' => 'Somma di ammonizioni', 'Suspended' => 'Squalifica'] as $r => $label) {
            $this->assertSame(['label' => $label, 'group' => AbsenceReasonLabel::GROUP_SUSPENDED], AbsenceReasonLabel::describe($r));
        }
    }

    public function test_body_part_injuries_are_translated(): void
    {
        $this->assertSame('Infortunio al ginocchio', AbsenceReasonLabel::describe('Knee Injury')['label']);
        $this->assertSame('Infortunio muscolare', AbsenceReasonLabel::describe('Muscle Injury')['label']);
        $this->assertSame("Infortunio al tendine d'Achille", AbsenceReasonLabel::describe('Achilles Tendon Injury')['label']);
        $this->assertSame("Infortunio all'occhio", AbsenceReasonLabel::describe('Eye injury')['label']);
        $this->assertSame('Legamento crociato', AbsenceReasonLabel::describe('Knee Injury - ACL')['label']);
        $this->assertSame(AbsenceReasonLabel::GROUP_INJURED, AbsenceReasonLabel::describe('Knee Injury')['group']);
    }

    public function test_non_injury_reasons_and_unknown_text(): void
    {
        $this->assertSame(['label' => 'Non a disposizione', 'group' => AbsenceReasonLabel::GROUP_OTHER], AbsenceReasonLabel::describe('Inactive'));
        $this->assertSame(['label' => 'Something New', 'group' => AbsenceReasonLabel::GROUP_INJURED], AbsenceReasonLabel::describe('Something New'));
        $this->assertSame(['label' => 'Indisponibile', 'group' => AbsenceReasonLabel::GROUP_OTHER], AbsenceReasonLabel::describe(null));
    }
}
