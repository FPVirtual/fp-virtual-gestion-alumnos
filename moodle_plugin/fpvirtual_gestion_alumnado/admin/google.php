<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Pestaña Google: CSV de altas y de bajas pendientes de cargar en Google Workspace.
 *
 * @package    local_fpvirtual_gestion_alumnado
 * @copyright  2026 FP virtual Aragón
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once($CFG->libdir . '/filelib.php');

use local_fpvirtual_gestion_alumnado\google_queue;

$component = 'local_fpvirtual_gestion_alumnado';

admin_externalpage_setup(
    \local_fpvirtual_gestion_alumnado\output\helper::PANEL,
    '',
    null,
    new moodle_url('/local/fpvirtual_gestion_alumnado/admin/google.php')
);
$context = context_system::instance();
require_capability('local/fpvirtual_gestion_alumnado:launch', $context);

$download = optional_param('download', '', PARAM_ALPHA);
$processed = optional_param('processed', '', PARAM_ALPHA);

// Las colas se modifican con el mismo bloqueo que la sincronización.
$withlock = function (callable $fn) use ($component) {
    $lock = \core\lock\lock_config::get_lock_factory($component)->get_lock('sync', 10);
    if (!$lock) {
        redirect(
            $GLOBALS['PAGE']->url,
            get_string('google:msg_locked', $component),
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }
    try {
        return $fn();
    } finally {
        $lock->release();
    }
};

if (in_array($download, google_queue::QUEUES, true)) {
    $csv = $withlock(function () use ($download) {
        google_queue::mark_downloaded($download);
        return google_queue::csv($download);
    });
    $filename = "{$download}_google_" . date('Ymd-His') . '.csv';
    send_file($csv, $filename, 0, 0, true, true, 'text/csv');
}

if (in_array($processed, google_queue::QUEUES, true) && confirm_sesskey()) {
    $count = $withlock(fn() => google_queue::mark_processed($processed));
    if ($count === null) {
        redirect($PAGE->url, get_string('google:msg_changed', $component), null, \core\output\notification::NOTIFY_ERROR);
    }
    redirect(
        $PAGE->url,
        get_string('google:msg_processed', $component, $count),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

echo $OUTPUT->header();
echo \local_fpvirtual_gestion_alumnado\output\helper::tabs('google');
echo $OUTPUT->heading(get_string('google:heading', $component));
echo html_writer::tag('p', get_string('google:intro', $component));

foreach (google_queue::QUEUES as $queue) {
    echo $OUTPUT->heading(get_string("google:{$queue}", $component), 3);
    echo html_writer::tag('p', get_string("google:{$queue}_desc", $component), ['class' => 'text-muted']);

    $items = google_queue::pending($queue);
    if (!$items) {
        echo html_writer::tag('p', get_string('google:empty', $component));
        continue;
    }
    echo html_writer::tag('p', get_string('google:pending', $component, (object)[
        'count' => count($items),
        'date' => userdate(google_queue::updated($queue)),
    ]));
    if ($queue === google_queue::ALTAS) {
        echo $OUTPUT->notification(get_string('google:passwords', $component), \core\output\notification::NOTIFY_WARNING);
    }

    $downloaded = google_queue::downloaded($queue);
    $current = $downloaded && $downloaded['version'] === google_queue::version($queue);

    $buttons = html_writer::link(
        new moodle_url($PAGE->url, ['download' => $queue]),
        get_string('google:download', $component),
        ['class' => 'btn btn-primary mr-2 me-2']
    );
    if ($current) {
        $buttons .= html_writer::start_tag('form', [
            'method' => 'post', 'action' => $PAGE->url->out(false), 'class' => 'd-inline',
            'onsubmit' => 'return confirm(' . json_encode(get_string('google:confirm_processed', $component)) . ');',
        ]);
        $buttons .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
        $buttons .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'processed', 'value' => $queue]);
        $buttons .= html_writer::empty_tag('input', ['type' => 'submit', 'class' => 'btn btn-success',
            'value' => get_string('google:processed', $component)]);
        $buttons .= html_writer::end_tag('form');
    }
    echo html_writer::div($buttons, 'mb-2');

    if ($current) {
        echo html_writer::tag(
            'p',
            get_string('google:downloaded', $component, userdate($downloaded['time'])),
            ['class' => 'text-muted']
        );
    } else if ($downloaded) {
        echo html_writer::tag('p', get_string('google:redownload', $component), ['class' => 'text-muted']);
    } else {
        echo html_writer::tag('p', get_string('google:download_first', $component), ['class' => 'text-muted']);
    }
}

echo $OUTPUT->footer();
