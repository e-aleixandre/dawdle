<?php

declare(strict_types=1);

namespace Dawdle\Tests\HookTable;

use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;

/** Exactly as many distinct setUp hooks as one case can time. */
abstract class ManyHooks extends TestCase
{
    #[Before] protected function prepare01(): void {}
    #[Before] protected function prepare02(): void {}
    #[Before] protected function prepare03(): void {}
    #[Before] protected function prepare04(): void {}
    #[Before] protected function prepare05(): void {}
    #[Before] protected function prepare06(): void {}
    #[Before] protected function prepare07(): void {}
    #[Before] protected function prepare08(): void {}
    #[Before] protected function prepare09(): void {}
    #[Before] protected function prepare10(): void {}
    #[Before] protected function prepare11(): void {}
    #[Before] protected function prepare12(): void {}
    #[Before] protected function prepare13(): void {}
    #[Before] protected function prepare14(): void {}
    #[Before] protected function prepare15(): void {}
    #[Before] protected function prepare16(): void {}
    #[Before] protected function prepare17(): void {}
    #[Before] protected function prepare18(): void {}
    #[Before] protected function prepare19(): void {}
    #[Before] protected function prepare20(): void {}
    #[Before] protected function prepare21(): void {}
    #[Before] protected function prepare22(): void {}
    #[Before] protected function prepare23(): void {}
    #[Before] protected function prepare24(): void {}
    #[Before] protected function prepare25(): void {}
    #[Before] protected function prepare26(): void {}
    #[Before] protected function prepare27(): void {}
    #[Before] protected function prepare28(): void {}
    #[Before] protected function prepare29(): void {}
    #[Before] protected function prepare30(): void {}
    #[Before] protected function prepare31(): void {}
    #[Before] protected function prepare32(): void {}
    #[Before] protected function prepare33(): void {}
    #[Before] protected function prepare34(): void {}
    #[Before] protected function prepare35(): void {}
    #[Before] protected function prepare36(): void {}
    #[Before] protected function prepare37(): void {}
    #[Before] protected function prepare38(): void {}
    #[Before] protected function prepare39(): void {}
    #[Before] protected function prepare40(): void {}
    #[Before] protected function prepare41(): void {}
    #[Before] protected function prepare42(): void {}
    #[Before] protected function prepare43(): void {}
    #[Before] protected function prepare44(): void {}
    #[Before] protected function prepare45(): void {}
    #[Before] protected function prepare46(): void {}
    #[Before] protected function prepare47(): void {}
    #[Before] protected function prepare48(): void {}
    #[Before] protected function prepare49(): void {}
    #[Before] protected function prepare50(): void {}
    #[Before] protected function prepare51(): void {}
    #[Before] protected function prepare52(): void {}
    #[Before] protected function prepare53(): void {}
    #[Before] protected function prepare54(): void {}
    #[Before] protected function prepare55(): void {}
    #[Before] protected function prepare56(): void {}
    #[Before] protected function prepare57(): void {}
    #[Before] protected function prepare58(): void {}
    #[Before] protected function prepare59(): void {}
    #[Before] protected function prepare60(): void {}
    #[Before] protected function prepare61(): void {}
    #[Before] protected function prepare62(): void {}
    #[Before] protected function prepare63(): void {}
    #[Before] protected function prepare64(): void {}
}
