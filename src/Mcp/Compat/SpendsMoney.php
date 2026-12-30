<?php

namespace Elcreator\aDataForSeo\Mcp\Compat;

use EvolutionCMS\eMCP\Contracts\WritesSite;

/** Stands in for eMCP's SpendsMoney on an eMCP that does not have it: the paid tool keeps the write gate it had. */
interface SpendsMoney extends WritesSite
{
}
