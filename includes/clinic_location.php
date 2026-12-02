<?php
function clinicAddressIsInMinglanilla(string $address): bool
{
    return preg_match('/\bminglanilla\b/i', $address) === 1
        && preg_match('/\bcebu\b/i', $address) === 1;
}
