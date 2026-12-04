<?php

declare(strict_types=1);

namespace App\Module\Shift\Domain\Entity;

use App\Module\Shift\Domain\Datev\DatevExportSettings;
use App\Module\Tenant\Domain\Entity\Tenant;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'shift_settings')]
#[ORM\UniqueConstraint(name: 'uq_settings_tenant', columns: ['tenant_id'])]
class ShiftSettings
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Tenant $tenant;

    /** Stunden/Woche bevor Überstunden beginnen */
    #[ORM\Column(type: 'smallint', options: ['unsigned' => true, 'default' => 40])]
    private int $overtimeLimit = 40;

    /** Mindestbesetzung pro Wochentag [Mo..So], 7 Einträge */
    #[ORM\Column(type: 'json')]
    private array $minStaff = [2, 2, 2, 2, 2, 1, 1];

    /**
     * Richtwert für die Personalbedarfs-Warnung: wie viele Gäste kann EIN
     * Mitarbeiter pro Stunde realistisch bedienen? Bewusst ein einfacher,
     * vom Tenant selbst einstellbarer Faktor statt einer "gelernten" Quote —
     * Fine-Dining und Schnellrestaurant unterscheiden sich hier zu stark,
     * um einen sinnvollen Default automatisch herzuleiten.
     */
    #[ORM\Column(type: 'smallint', options: ['unsigned' => true, 'default' => 8])]
    private int $guestsPerStaffPerHour = 8;

    /**
     * §5 ArbZG: ab welcher Lücke zwischen Check-out und nächstem Check-in eine
     * Ruhezeitprüfung überhaupt erst greift. Kürzere Lücken gelten als Pause
     * innerhalb derselben Schicht (z. B. Mittagspause), nicht als eigenständiger
     * neuer Arbeitseinsatz — sonst würde jedes Wiedereinstempeln nach einer Pause
     * fälschlich als Verstoß gemeldet werden. Kein Gesetzeswert, sondern eine vom
     * Tenant einstellbare Näherung (Default 4h), s. WorkingTimeComplianceChecker.
     */
    #[ORM\Column(type: 'smallint', options: ['unsigned' => true, 'default' => 240])]
    private int $breakGapThresholdMinutes = 240;

    /**
     * Vergessenes Ausstempeln: nach so vielen Minuten seit dem Einstempeln beendet
     * das System den Eintrag und markiert ihn zur Prüfung (TimeClockEntry::autoClose).
     * 0 = aus. Default 12 Std.: 10 Std. Höchstarbeitszeit (§3 ArbZG) plus Pausen
     * und etwas Puffer — kürzer würde echte lange Schichten abschneiden.
     */
    #[ORM\Column(type: 'smallint', options: ['unsigned' => true, 'default' => 720])]
    private int $autoCloseAfterMinutes = 720;

    /** Konfigurierbare Zeiten für die built-in Schichten (early/late/night) */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $shiftTimes = null;

    /** Selbst angelegte, zusätzliche Schichttypen */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $userShifts = null;

    /**
     * Stammdaten für den DATEV-LODAS-Export der Zeiterfassung (Berater-/Mandanten-
     * nummer, Lohnart, DATEV-Personalnummer je Mitarbeiter). Liegt hier und nicht
     * am Staff-Datensatz, weil es reine Lohnabrechnungs-Konfiguration des
     * Schichtplan-Add-ons ist — analog zu ShiftWage. Format: s. DatevExportSettings::toArray().
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $datevExport = null;

    public function __construct(Tenant $tenant)
    {
        $this->id     = Uuid::v7();
        $this->tenant = $tenant;
    }

    public function getId(): Uuid       { return $this->id; }
    public function getTenant(): Tenant { return $this->tenant; }
    public function getOvertimeLimit(): int { return $this->overtimeLimit; }
    public function getMinStaff(): array    { return $this->minStaff; }
    public function getShiftTimes(): ?array { return $this->shiftTimes; }
    public function getUserShifts(): ?array { return $this->userShifts; }
    public function getGuestsPerStaffPerHour(): int { return $this->guestsPerStaffPerHour; }
    public function getBreakGapThresholdMinutes(): int { return $this->breakGapThresholdMinutes; }
    public function getAutoCloseAfterMinutes(): int { return $this->autoCloseAfterMinutes; }
    public function getDatevExportSettings(): DatevExportSettings { return DatevExportSettings::fromArray($this->datevExport); }

    public function setOvertimeLimit(int $limit): void { $this->overtimeLimit = max(1, $limit); }
    public function setMinStaff(array $minStaff): void { $this->minStaff = $minStaff; }
    public function setShiftTimes(?array $shiftTimes): void { $this->shiftTimes = $shiftTimes; }
    public function setUserShifts(?array $userShifts): void { $this->userShifts = $userShifts; }
    public function setGuestsPerStaffPerHour(int $value): void { $this->guestsPerStaffPerHour = max(1, $value); }
    public function setDatevExportSettings(DatevExportSettings $settings): void { $this->datevExport = $settings->toArray(); }

    /** 0 = aus, sonst 6–24 Std. — unter 6 Std. würde normale Schichten abschneiden. */
    public function setAutoCloseAfterMinutes(int $minutes): void
    {
        $this->autoCloseAfterMinutes = $minutes <= 0 ? 0 : max(360, min(1440, $minutes));
    }

    /** Geklammert auf 30 Min. bis 10 Std. — muss unter der 11h-Ruhezeit-Grenze bleiben, sonst wäre die Prüfung wirkungslos. */
    public function setBreakGapThresholdMinutes(int $minutes): void { $this->breakGapThresholdMinutes = max(30, min(600, $minutes)); }
}
