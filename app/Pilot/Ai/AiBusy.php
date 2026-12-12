<?php

namespace App\Pilot\Ai;

/**
 * Thrown when the AI service could not be reached for a live chat even though a key is set up (a network blip,
 * timeout or a momentary outage). It means "try again shortly", NOT "answer with the offline brain" — so the
 * autopilot never sends a weak, generic reply in the owner's name just because the internet hiccuped.
 */
class AiBusy extends \RuntimeException
{
}
