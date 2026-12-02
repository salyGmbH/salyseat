<?php

declare(strict_types=1);

namespace App\Module\Audit\Application;

use App\Module\Audit\Domain\Entity\AuditLogEntry;
use App\Module\Audit\Domain\Repository\AuditLogRepositoryInterface;
use App\Module\Tenant\Domain\Entity\Tenant;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Schreibt einen Audit-Eintrag NACH der erfolgreichen Fachaktion — aber nur,
 * wenn für die Aktion die Mitarbeiter-ID-Abfrage aktiv ist (Produktentscheidung:
 * der Verlauf ist das Protokoll der Mitarbeiter-ID-Abfrage, kein vollständiges
 * Änderungsprotokoll). Ist die Abfrage für eine Aktion aus, entsteht kein Eintrag.
 *
 * Bewusst nicht in derselben Transaktion wie die Aktion selbst: Ein Fehler beim
 * Protokollieren darf eine bereits angenommene Reservierung/Stornierung nicht
 * zurückdrehen (für den Gast wäre das schlimmer als eine Lücke im Protokoll).
 * Der Preis: Schlägt der Insert fehl, fehlt der Eintrag — das wird hier als
 * Error geloggt, damit es im Monitoring auffällt, statt still zu verschwinden.
 */
final class AuditLogger
{
    public function __construct(
        private readonly AuditLogRepositoryInterface $repo,
        private readonly LoggerInterface $logger,
        private readonly StaffIdCheckPolicy $policy,
    ) {}

    /**
     * @param string $staffIdCheck Schlüssel der Mitarbeiter-ID-Abfrage, an die der
     *                             Eintrag gekoppelt ist (StaffIdCheckPolicy::…)
     */
    public function record(
        string $staffIdCheck,
        Tenant $tenant,
        string $entityType,
        Uuid $entityId,
        string $action,
        AuditActor $actor,
        ?array $changes = null,
        ?\DateTimeImmutable $subjectFrom = null,
        ?\DateTimeImmutable $subjectTo = null,
    ): void {
        // Settings werden zum Zeitpunkt der Aktion gelesen: wer die Abfrage
        // ausschaltet, erzeugt ab sofort keine Einträge mehr; bestehende bleiben.
        if (!$this->policy->isEnabled($tenant, $staffIdCheck)) {
            return;
        }

        try {
            $this->repo->save(new AuditLogEntry(
                tenant:         $tenant,
                entityType:     $entityType,
                entityId:       $entityId,
                action:         $action,
                employeeNumber: $actor->employeeNumber,
                staffName:      $actor->staffName,
                userId:         $actor->userId,
                userLabel:      $actor->userLabel,
                changes:        $changes,
                subjectFrom:    $subjectFrom,
                subjectTo:      $subjectTo,
            ));
        } catch (\Throwable $e) {
            $this->logger->error('Audit-Eintrag konnte nicht gespeichert werden', [
                'tenant_id'       => $tenant->getId()->toRfc4122(),
                'entity_type'     => $entityType,
                'entity_id'       => $entityId->toRfc4122(),
                'action'          => $action,
                'employee_number' => $actor->employeeNumber,
                'exception'       => $e->getMessage(),
            ]);
        }
    }
}
