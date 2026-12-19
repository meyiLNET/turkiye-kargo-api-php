<?php
declare(strict_types=1);

namespace MeyiLNET\TurkeyCargo\Dto;

final class AddressDto
{
    public function __construct(
        public readonly string $fullName,
        public readonly string $firstName = '',
        public readonly string $lastName = '',
        public readonly string $phone = '',
        public readonly string $email = '',
        public readonly string $city = '',
        public readonly string $district = '',
        public readonly string $neighborhood = '',
        public readonly string $addressLine = '',
        public readonly string $postalCode = '',
        public readonly string $companyName = '',
        public readonly string $taxNumber = '',
        public readonly string $tcIdentity = '',
    ) {
    }
}
