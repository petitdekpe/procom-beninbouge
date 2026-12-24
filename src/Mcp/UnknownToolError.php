<?php

namespace App\Mcp;

/** Outil demandé qui n'existe pas : erreur de protocole (JSON-RPC -32602). */
final class UnknownToolError extends \InvalidArgumentException
{
}
