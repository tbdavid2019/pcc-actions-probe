<?php
/**
 * Minimal stub for pixframework base classes so upstream Entity.php and
 * EntityData.php can be loaded verbatim for their static helper methods
 * without requiring PostgreSQL or the full pixframework runtime.
 */

if (!class_exists('Pix_Table_Row')) {
    class Pix_Table_Row
    {
    }
}

if (!class_exists('Pix_Table')) {
    class Pix_Table
    {
    }
}
