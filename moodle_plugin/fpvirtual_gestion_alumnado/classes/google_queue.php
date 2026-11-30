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

namespace local_fpvirtual_gestion_alumnado;

use local_fpvirtual_gestion_alumnado\sync\report;

/**
 * Colas de cuentas pendientes de cargar en Google Workspace.
 *
 * - altas: cuentas creadas (con su contraseña inicial) y alumnado reactivado cuya baja ya se
 *   había procesado en Google. Se acumulan ejecución tras ejecución.
 * - bajas: alumnado que no figura en SIGAD y está suspendido en Moodle, menos el que ya se
 *   marcó como procesado. Se recalcula en cada ejecución.
 *
 * Al marcar una cola como procesada se vacía (y las bajas pasan al registro de procesadas).
 * Solo se puede marcar lo que se ha descargado: si la cola cambia después de descargarla,
 * hay que volver a descargarla.
 *
 * Ficheros JSON con permisos 0600 en {dataroot}/fpvirtual_gestion_alumnado/google/.
 *
 * @package    local_fpvirtual_gestion_alumnado
 * @copyright  2026 FP virtual Aragón
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class google_queue {
    /** @var string Cola de altas y reactivaciones (estado Active). */
    public const ALTAS = 'altas';

    /** @var string Cola de bajas (estado Suspended). */
    public const BAJAS = 'bajas';

    /** @var string[] Colas válidas. */
    public const QUEUES = [self::ALTAS, self::BAJAS];

    /** @var string Registro de bajas ya procesadas en Google, por username. */
    protected const PROCESSED = 'bajas_procesadas';

    /**
     * Directorio de las colas (lo crea si no existe).
     *
     * @return string
     */
    public static function dir(): string {
        global $CFG;
        $dir = $CFG->dataroot . '/fpvirtual_gestion_alumnado/google';
        check_dir_exists($dir, true, true);
        return $dir;
    }

    /**
     * Lee un fichero JSON de la cola.
     *
     * @param string $name
     * @return array
     */
    protected static function read(string $name): array {
        $path = self::dir() . "/{$name}.json";
        if (!is_readable($path)) {
            return [];
        }
        return json_decode((string)file_get_contents($path), true) ?: [];
    }

    /**
     * Escribe (o borra si está vacío) un fichero JSON de la cola.
     *
     * @param string $name
     * @param array $data
     */
    protected static function write(string $name, array $data): void {
        $path = self::dir() . "/{$name}.json";
        if (!$data) {
            @unlink($path);
            return;
        }
        file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
        chmod($path, 0600);
    }

    /**
     * Elementos pendientes de una cola.
     *
     * @param string $queue
     * @return array[]
     */
    public static function pending(string $queue): array {
        return array_values(self::read($queue));
    }

    /**
     * Huella del contenido actual de una cola ('' si está vacía).
     *
     * @param string $queue
     * @return string
     */
    public static function version(string $queue): string {
        $items = self::pending($queue);
        return $items ? sha1(json_encode($items)) : '';
    }

    /**
     * Fecha de la última modificación de una cola (0 si está vacía).
     *
     * @param string $queue
     * @return int
     */
    public static function updated(string $queue): int {
        $path = self::dir() . "/{$queue}.json";
        return is_file($path) ? (int)filemtime($path) : 0;
    }

    /**
     * Última descarga de una cola: ['version' => ..., 'time' => ...] o null.
     *
     * @param string $queue
     * @return array|null
     */
    public static function downloaded(string $queue): ?array {
        $data = self::read("{$queue}_descarga");
        return $data ?: null;
    }

    /**
     * Actualiza las colas tras una ejecución en modo apply.
     *
     * @param array[] $created altas de {@see \local_fpvirtual_gestion_alumnado\sync\result::$created}
     * @param array[] $reactivated usuarios reactivados: username, firstname, lastname, email
     * @param array[] $suspensions {@see \local_fpvirtual_gestion_alumnado\sync\analyzer::google_suspensions()}
     * @param int $runid
     * @return array recuento: altas, reactivaciones, bajas (pendientes tras la actualización)
     */
    public static function update_after_apply(array $created, array $reactivated, array $suspensions, int $runid): array {
        $now = time();
        $altas = self::pending(self::ALTAS);
        $processed = self::read(self::PROCESSED);

        foreach ($created as $c) {
            $altas[] = [
                'tipo' => 'alta', 'username' => $c['username'], 'firstname' => $c['firstname'],
                'lastname' => $c['lastname'], 'email' => $c['email'], 'password' => $c['password'],
                'emailsigad' => $c['emailsigad'], 'runid' => $runid, 'time' => $now,
            ];
        }

        // Reactivados en Moodle cuya cuenta se suspendió en Google: hay que reactivarla.
        $reactivaciones = 0;
        foreach ($reactivated as $u) {
            if (!isset($processed[$u['username']])) {
                continue;
            }
            unset($processed[$u['username']]);
            $altas[] = [
                'tipo' => 'reactivacion', 'username' => $u['username'], 'firstname' => $u['firstname'],
                'lastname' => $u['lastname'], 'email' => $u['email'], 'password' => '', 'emailsigad' => '',
                'runid' => $runid, 'time' => $now,
            ];
            $reactivaciones++;
        }

        // Bajas: la lista completa menos las ya procesadas en Google.
        $bajas = [];
        foreach ($suspensions as $u) {
            if (!isset($processed[$u['username']])) {
                $bajas[] = $u;
            }
        }

        // Solo se reescribe lo que cambia, para no invalidar una descarga sin motivo.
        if ($created || $reactivaciones) {
            self::write(self::ALTAS, $altas);
        }
        if ($reactivaciones) {
            self::write(self::PROCESSED, $processed);
        }
        if (self::version(self::BAJAS) !== ($bajas ? sha1(json_encode($bajas)) : '')) {
            self::write(self::BAJAS, $bajas);
        }

        return ['altas' => count($created), 'reactivaciones' => $reactivaciones, 'bajas' => count($bajas)];
    }

    /**
     * CSV de una cola, en formato de carga masiva de usuarios de Google Workspace.
     *
     * @param string $queue
     * @return string
     */
    public static function csv(string $queue): string {
        $items = self::pending($queue);
        if ($queue === self::BAJAS) {
            return report::google_suspend_csv($items);
        }
        $rows = [report::GOOGLE_HEADER];
        foreach ($items as $a) {
            $rows[] = [$a['firstname'], $a['lastname'], $a['email'], $a['password'], '', '/Alumnado', '',
                $a['emailsigad'], $a['emailsigad'], 'Active'];
        }
        return report::csv($rows);
    }

    /**
     * Registra la descarga de una cola (solo se podrá marcar como procesado lo descargado).
     *
     * @param string $queue
     * @return string versión descargada
     */
    public static function mark_downloaded(string $queue): string {
        $version = self::version($queue);
        self::write("{$queue}_descarga", ['version' => $version, 'time' => time()]);
        return $version;
    }

    /**
     * Marca una cola como procesada en Google y la vacía.
     *
     * Las bajas pasan al registro de procesadas: no vuelven a salir mientras sigan suspendidas,
     * y si se reactivan en Moodle aparecen en la cola de altas como reactivación.
     *
     * @param string $queue
     * @return int|null número de cuentas procesadas; null si la cola ha cambiado desde la descarga
     */
    public static function mark_processed(string $queue): ?int {
        $items = self::pending($queue);
        $downloaded = self::downloaded($queue);
        if (!$items || !$downloaded || $downloaded['version'] !== self::version($queue)) {
            return $items ? null : 0;
        }
        if ($queue === self::BAJAS) {
            $processed = self::read(self::PROCESSED);
            $now = time();
            foreach ($items as $u) {
                $processed[$u['username']] = ['userid' => $u['userid'], 'email' => $u['email'], 'time' => $now];
            }
            self::write(self::PROCESSED, $processed);
        }
        self::write($queue, []);
        self::write("{$queue}_descarga", []);
        return count($items);
    }
}
