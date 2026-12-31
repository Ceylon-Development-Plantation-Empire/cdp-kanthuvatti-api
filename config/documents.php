<?php

/*
 * The fonts of every printed document. They are fixed here on purpose: a template cannot choose one,
 * because Tamil only shapes correctly in a font that has been checked with it.
 */
return [
    'font_tamil' => 'notosanstamil',
    'font_latin' => 'notosans',

    // Filler rows in a template's sample preview, enough to show a table that runs over a page.
    // Not a loan term: real documents take their rows from the loan's schedule.
    'sample_rows' => 40,
];
