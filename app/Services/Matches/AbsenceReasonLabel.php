<?php

namespace App\Services\Matches;

/**
 * Display only: turns the provider's absence reason (API-Football, English) into a short Italian label and a group
 * for the match-page sidebar. Never used by any calculator; unknown reasons keep the original text.
 */
final class AbsenceReasonLabel
{
    public const GROUP_SUSPENDED = 'suspended';
    public const GROUP_INJURED   = 'injured';
    public const GROUP_OTHER     = 'other';

    private const SUSPENDED = [
        'Red Card'    => 'Espulsione',
        'Yellow Cards' => 'Somma di ammonizioni',
        'Suspended'   => 'Squalifica',
        'Doping'      => 'Squalifica (doping)',
    ];

    private const BODY = [
        'Knee' => 'al ginocchio', 'Muscle' => 'muscolare', 'Thigh' => 'alla coscia', 'Ankle' => 'alla caviglia',
        'Hamstring' => 'al bicipite femorale', 'Calf' => 'al polpaccio', 'Groin' => "all'inguine", 'Foot' => 'al piede',
        'Shoulder' => 'alla spalla', 'Leg' => 'alla gamba', 'Back' => 'alla schiena', 'Hip' => "all'anca",
        'Achilles Tendon' => "al tendine d'Achille", 'Ribs' => 'alle costole', 'Rib' => 'alle costole', 'Toe' => "all'alluce",
        'Arm' => 'al braccio', 'Heel' => 'al tallone', 'Wrist' => 'al polso', 'Head' => 'alla testa', 'Neck' => 'al collo',
        'Hand' => 'alla mano', 'Face' => 'al volto', 'Eye' => "all'occhio", 'Collarbone' => 'alla clavicola',
        'Elbow' => 'al gomito', 'Tooth' => 'al dente', 'Chest' => 'al torace',
    ];

    private const FIXED = [
        'Injury' => 'Infortunio', 'Knee Injury - ACL' => 'Legamento crociato', 'Broken Leg' => 'Frattura alla gamba',
        'Jumpers Knee' => 'Tendinite al ginocchio', 'Knock' => 'Botta', 'Inactive' => 'Non a disposizione',
        "Coach's decision" => "Scelta dell'allenatore", 'Lacking Match Fitness' => 'Condizione non ottimale',
        'Surgery' => 'Operazione', 'Personal Reasons' => 'Motivi personali', 'Abdominal strain' => 'Stiramento addominale',
        'Hernia' => 'Ernia', 'Broken shinbone' => 'Frattura della tibia', 'Heart Problems' => 'Problemi cardiaci',
        'Rest' => 'Riposo', 'Concussion' => 'Commozione cerebrale', 'Muscle Bruise' => 'Contusione muscolare',
        'Loan agreement' => 'Clausola del prestito', 'Broken calfbone' => 'Frattura del perone', 'Health problems' => 'Problemi di salute',
        'Broken nose' => 'Frattura del naso', 'Broken Collarbone' => 'Frattura della clavicola', 'Broken Fibula' => 'Frattura del perone',
        'Sprained Ankle' => 'Distorsione alla caviglia', 'Contusion' => 'Contusione', 'Broken jawbone' => 'Frattura della mandibola',
        'Broken Ankle' => 'Frattura alla caviglia', 'Transfer negotiations' => 'Trattativa di mercato', 'Illness' => 'Malattia',
    ];

    private const NON_INJURY = ['Inactive', "Coach's decision", 'Personal Reasons', 'Rest', 'Loan agreement', 'Transfer negotiations', 'Lacking Match Fitness'];

    /** @return array{label: string, group: string} */
    public static function describe(?string $reason): array
    {
        $r = trim((string) $reason);
        if ($r === '') {
            return ['label' => 'Indisponibile', 'group' => self::GROUP_OTHER];
        }
        if (isset(self::SUSPENDED[$r])) {
            return ['label' => self::SUSPENDED[$r], 'group' => self::GROUP_SUSPENDED];
        }
        $group = in_array($r, self::NON_INJURY, true) ? self::GROUP_OTHER : self::GROUP_INJURED;
        if (isset(self::FIXED[$r])) {
            return ['label' => self::FIXED[$r], 'group' => $group];
        }
        if (preg_match('/^(.+?) injury$/i', $r, $m)) {
            $part = self::BODY[ucwords(strtolower($m[1]))] ?? self::BODY[$m[1]] ?? null;
            if ($part !== null) {
                return ['label' => 'Infortunio ' . $part, 'group' => self::GROUP_INJURED];
            }
        }

        return ['label' => $r, 'group' => $group];
    }
}
