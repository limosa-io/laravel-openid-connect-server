<?php

namespace Idaas\Passport\Bridge;

use Idaas\OpenID\Entities\ClaimEntityInterface;
use Idaas\OpenID\Repositories\ClaimRepositoryInterface;

class ClaimEntity implements ClaimEntityInterface
{
    protected $identifier;
    protected $type;
    protected $essential;

    public function __construct($identifier, $type, $essential)
    {
        $this->identifier = $identifier;
        $this->type = $type;
        $this->essential = $essential;
    }

    public static function fromJson(array $json)
    {
        return new self($json['identifier'] ?? $json['id'], $json['type'], (bool) ($json['essential'] ?? false));
    }

    /** Normalize raw JSON, Eloquent casts and entities returned by custom repositories. */
    public static function fromJsonArray($json, ?ClaimRepositoryInterface $repository = null): array
    {
        if (is_string($json)) {
            $json = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        }

        $claims = [];
        foreach ($json ?? [] as $row) {
            if ($row instanceof ClaimEntityInterface) {
                $claim = new self($row->getIdentifier(), $row->getType(), (bool) $row->getEssential());
            } else {
                if (is_string($row)) {
                    $row = json_decode($row, true, 512, JSON_THROW_ON_ERROR);
                }
                $claim = self::fromJson((array) $row);
            }

            if ($repository) {
                $claim = $repository->getClaimEntityByIdentifier(
                    $claim->getIdentifier(), $claim->getType(), $claim->getEssential()
                );
            }
            if ($claim !== null) {
                $claims[] = $claim;
            }
        }

        return $claims;
    }

    public function getIdentifier()
    {
        return $this->identifier;
    }

    public function getType()
    {
        return $this->type;
    }

    public function getEssential()
    {
        return $this->essential;
    }

    public function jsonSerialize(): array
    {
        return [
            'identifier' => $this->getIdentifier(),
            'type' => $this->getType(),
            'essential' => $this->getEssential()
        ];
    }
}
