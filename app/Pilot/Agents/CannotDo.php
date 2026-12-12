<?php

namespace App\Pilot\Agents;

/** A task an employee honestly cannot do right now. The message tells the owner why and what to change. */
class CannotDo extends \RuntimeException
{
}
