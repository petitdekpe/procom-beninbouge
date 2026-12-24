<?php

namespace App\Mcp;

/**
 * Refus ou erreur d'un outil, rendu à l'IA comme résultat en erreur
 * (« isError ») pour qu'elle puisse l'expliquer ou corriger sa demande.
 */
final class ToolError extends \RuntimeException
{
    /** @param array<string, mixed> $details */
    public function __construct(string $message, private array $details = [])
    {
        parent::__construct($message);
    }

    /** @return array<string, mixed> */
    public function getDetails(): array
    {
        return $this->details;
    }
}
