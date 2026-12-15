<?php

declare(strict_types=1);

namespace Dawdle\Tests\Support\Reset;

use Doctrine\ORM\Mapping as ORM;

/** The only entity of its directory, so a purge loads no other mapping. */
#[ORM\Entity]
#[ORM\Table(name: 'reset_row')]
final class Row
{
    #[ORM\Id, ORM\Column(type: 'integer'), ORM\GeneratedValue]
    public ?int $id = null;
}
