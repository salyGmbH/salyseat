<?php

declare(strict_types=1);

namespace App\Module\Reservation\Application\Dto;

use App\Module\Reservation\Domain\Entity\Reservation;

final readonly class ReservationDto
{
    private function __construct(
        public string $id,
        public string $token,
        public string $status,
        public string $venueId,
        public string $venueName,
        public string $guestName,
        public ?string $guestFirstName,
        public string $guestEmail,
        public ?string $guestPhone,
        public ?string $guestNotes,
        public ?string $occasion,
        public int $partySize,
        public ?int $tableNumber,
        public ?array $tableIds,
        public string $startsAt,
        public string $endsAt,
        public ?string $adminNotes,
        public string $createdAt,
        public array $guestGasttypen,
        public array $guestHinweise,
        public ?string $guestId,
        public ?string $guestInternalNotes,
        public bool $guestBlocked,
        public ?string $guestBlockedReason,
        public int $guestNoShowCount,
        public ?string $paymentStatus,
        public ?string $paymentCaptureMethod,
        public bool $depositRequired,
        public ?string $source,
        public ?string $hotelRoomNumber,
        /** @var array<int, array{package_id: string, package_name: string, price_per_person: ?int, quantity: int}> */
        public array $packages,
        public int $kinderStuehle,
    ) {}

    public static function fromEntity(Reservation $r): self
    {
        return new self(
            id:               $r->getId()->toRfc4122(),
            token:            $r->getToken(),
            status:           $r->getStatus(),
            venueId:          $r->getVenue()->getId()->toRfc4122(),
            venueName:        $r->getVenue()->getName(),
            guestName:        $r->getGuestName(),
            guestFirstName:   $r->getGuestFirstName(),
            guestEmail:       $r->getGuestEmail(),
            guestPhone:       $r->getGuestPhone(),
            guestNotes:       $r->getGuestNotes(),
            occasion:         $r->getOccasion(),
            partySize:        $r->getPartySize(),
            tableNumber:      $r->getTableNumber(),
            tableIds:         $r->getTableIds(),
            startsAt:         $r->getStartsAt()->format(\DateTimeInterface::ATOM),
            endsAt:           $r->getEndsAt()->format(\DateTimeInterface::ATOM),
            adminNotes:       $r->getAdminNotes(),
            createdAt:        $r->getCreatedAt()->format(\DateTimeInterface::ATOM),
            guestGasttypen:       $r->getGuest()?->getGasttypen() ?? [],
            guestHinweise:        $r->getGuest()?->getHinweise() ?? [],
            guestId:              $r->getGuest()?->getId()->toRfc4122(),
            guestInternalNotes:   $r->getGuest()?->getInternalNotes(),
            guestBlocked:         $r->getGuest()?->isBlocked() ?? false,
            guestBlockedReason:   $r->getGuest()?->getBlockedReason(),
            guestNoShowCount:     $r->getGuest()?->getNoShowCount() ?? 0,
            paymentStatus:        $r->getPaymentStatus(),
            paymentCaptureMethod: $r->getPaymentCaptureMethod(),
            depositRequired:      $r->isDepositRequired(),
            source:               $r->getSource(),
            hotelRoomNumber:      $r->getHotelRoomNumber(),
            packages:             array_map(static fn ($p) => [
                'package_id'        => $p->getPackageId(),
                'package_name'      => $p->getPackageName(),
                'price_per_person'  => $p->getPricePerPerson(),
                'quantity'          => $p->getQuantity(),
            ], $r->getPackages()->toArray()),
            kinderStuehle:        $r->getKinderStuehle(),
        );
    }

    public function toArray(): array
    {
        return [
            'id'          => $this->id,
            'token'       => $this->token,
            'status'      => $this->status,
            'venue_id'    => $this->venueId,
            'venue_name'  => $this->venueName,
            'guest_name'  => $this->guestName,
            'guest_first_name' => $this->guestFirstName,
            'guest_email' => $this->guestEmail,
            'guest_phone' => $this->guestPhone,
            'guest_notes'  => $this->guestNotes,
            'occasion'     => $this->occasion,
            'party_size'   => $this->partySize,
            'table_number' => $this->tableNumber,
            'table_ids'    => $this->tableIds,
            'starts_at'    => $this->startsAt,
            'ends_at'     => $this->endsAt,
            'admin_notes'       => $this->adminNotes,
            'created_at'        => $this->createdAt,
            'guest_gasttypen'       => $this->guestGasttypen,
            'guest_hinweise'        => $this->guestHinweise,
            'guest_id'              => $this->guestId,
            'guest_internal_notes'  => $this->guestInternalNotes,
            'guest_blocked'         => $this->guestBlocked,
            'guest_blocked_reason'  => $this->guestBlockedReason,
            'guest_no_show_count'   => $this->guestNoShowCount,
            'payment_status'         => $this->paymentStatus,
            'payment_capture_method' => $this->paymentCaptureMethod,
            'deposit_required'       => $this->depositRequired,
            'source'                 => $this->source,
            'hotel_room_number'      => $this->hotelRoomNumber,
            'packages'               => $this->packages,
            'kinder_stuehle'         => $this->kinderStuehle,
        ];
    }
}
