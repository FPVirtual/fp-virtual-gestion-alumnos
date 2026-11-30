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

/**
 * Tests de las colas de Google (altas, bajas y marcado como procesado).
 *
 * @package    local_fpvirtual_gestion_alumnado
 * @copyright  2026 FP virtual Aragón
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_fpvirtual_gestion_alumnado\google_queue
 */
final class google_queue_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * Alta tal como la deja el applier.
     *
     * @param string $username
     * @return array
     */
    private function alta(string $username): array {
        return ['username' => $username, 'firstname' => 'Ana', 'lastname' => 'Pérez',
            'email' => "{$username}@fpvirtualaragon.es", 'password' => 'Secreta-1', 'emailsigad' => 'ana@example.com'];
    }

    /**
     * Baja tal como la devuelve analyzer::google_suspensions().
     *
     * @param string $username
     * @param int $userid
     * @return array
     */
    private function baja(string $username, int $userid): array {
        return ['userid' => $userid, 'username' => $username, 'firstname' => 'Luis', 'lastname' => 'Gil',
            'email' => "{$username}@fpvirtualaragon.es", 'yasuspendido' => true];
    }

    public function test_altas_se_acumulan_y_se_vacian_al_procesar(): void {
        google_queue::update_after_apply([$this->alta('11111111h')], [], [], 1);
        google_queue::update_after_apply([$this->alta('22222222j')], [], [], 2);

        $this->assertCount(2, google_queue::pending(google_queue::ALTAS));
        $csv = google_queue::csv(google_queue::ALTAS);
        $this->assertStringContainsString('Secreta-1', $csv);
        $this->assertStringContainsString(',Active', $csv);

        // Sin descargar no se puede marcar como procesado.
        $this->assertNull(google_queue::mark_processed(google_queue::ALTAS));

        google_queue::mark_downloaded(google_queue::ALTAS);
        $this->assertSame(2, google_queue::mark_processed(google_queue::ALTAS));
        $this->assertSame([], google_queue::pending(google_queue::ALTAS));
        $this->assertSame(0, google_queue::mark_processed(google_queue::ALTAS));
    }

    public function test_no_se_procesa_lo_que_cambia_despues_de_descargar(): void {
        google_queue::update_after_apply([$this->alta('11111111h')], [], [], 1);
        google_queue::mark_downloaded(google_queue::ALTAS);
        google_queue::update_after_apply([$this->alta('22222222j')], [], [], 2);

        $this->assertNull(google_queue::mark_processed(google_queue::ALTAS));
        $this->assertCount(2, google_queue::pending(google_queue::ALTAS));
    }

    public function test_bajas_procesadas_no_se_repiten_y_se_reactivan(): void {
        $luis = $this->baja('33333333p', 30);
        $eva = $this->baja('44444444a', 40);

        google_queue::update_after_apply([], [], [$luis], 1);
        $this->assertStringEndsWith(',Suspended', trim(google_queue::csv(google_queue::BAJAS)));
        google_queue::mark_downloaded(google_queue::BAJAS);
        $this->assertSame(1, google_queue::mark_processed(google_queue::BAJAS));

        // Al día siguiente Luis sigue de baja (ya procesado) y aparece Eva.
        $colas = google_queue::update_after_apply([], [], [$luis, $eva], 2);
        $this->assertSame(1, $colas['bajas']);
        $this->assertSame(['44444444a'], array_column(google_queue::pending(google_queue::BAJAS), 'username'));

        // Luis vuelve a SIGAD y se reactiva en Moodle: su cuenta de Google se reactiva.
        $colas = google_queue::update_after_apply([], [$luis], [$eva], 3);
        $this->assertSame(1, $colas['reactivaciones']);
        $altas = google_queue::pending(google_queue::ALTAS);
        $this->assertSame(['reactivacion'], array_column($altas, 'tipo'));
        $this->assertSame('', $altas[0]['password']);

        // Si vuelve a causar baja, vuelve a salir en la cola de bajas.
        google_queue::update_after_apply([], [], [$luis, $eva], 4);
        $this->assertSame(
            ['33333333p', '44444444a'],
            array_column(google_queue::pending(google_queue::BAJAS), 'username')
        );
    }

    public function test_reactivado_sin_baja_procesada_no_va_a_altas(): void {
        google_queue::update_after_apply([], [], [$this->baja('33333333p', 30)], 1);
        $colas = google_queue::update_after_apply([], [$this->baja('33333333p', 30)], [], 2);

        $this->assertSame(0, $colas['reactivaciones']);
        $this->assertSame([], google_queue::pending(google_queue::ALTAS));
        $this->assertSame([], google_queue::pending(google_queue::BAJAS));
    }

    public function test_bajas_iguales_no_invalidan_la_descarga(): void {
        $luis = $this->baja('33333333p', 30);
        google_queue::update_after_apply([], [], [$luis], 1);
        google_queue::mark_downloaded(google_queue::BAJAS);
        google_queue::update_after_apply([], [], [$luis], 2);

        $this->assertSame(1, google_queue::mark_processed(google_queue::BAJAS));
    }
}
