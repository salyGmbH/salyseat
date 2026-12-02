<?php

declare(strict_types=1);

namespace App\Module\Audit\Application\Dto;

use App\Module\Audit\Domain\Entity\AuditLogEntry;

final class AuditLogEntryDto
{
    public static function toArray(AuditLogEntry $e): array
    {
        return [
            'id'              => $e->getId()->toRfc4122(),
            'entity_type'     => $e->getEntityType(),
            'entity_id'       => $e->getEntityId()->toRfc4122(),
            'action'          => $e->getAction(),
            'employee_number' => $e->getEmployeeNumber(),
            'staff_name'      => $e->getStaffName(),
            'user_label'      => $e->getUserLabel(),
            'changes'         => $e->getChanges(),
            'created_at'      => $e->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }
}
