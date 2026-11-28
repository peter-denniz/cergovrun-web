<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

enum StavPrihlasenia: string
{
    case Ok = 'ok';
    case Zle = 'zle';
    case Blokovane = 'blokovane';
    case ZablokovanyUcet = 'zablokovany_ucet';
}
