<?php

namespace App\Http\Modules\Pilas\Templates;

/**
 * Geometría de cimentación de la Torre 3 de Ciudadela San Miguel (74 pilas), tomada de la
 * herramienta de seguimiento de pilas usada en obra. Coordenadas en metros desde el eje R / eje 6.
 */
class SanMiguelTorre3
{
    public const KEY = 'san_miguel_torre3';
    public const LABEL = 'Ciudadela San Miguel · Torre 3 (74 pilas)';

    public static function layout(): array
    {
        return [
            'default_target_depth' => 19.50,
            'default_bell_start_depth' => 18.00,
            'axes_x' => [
                ['name' => 'R', 'pos' => 0.00, 'dim' => '1.73'],
                ['name' => 'Q', 'pos' => 1.73, 'dim' => '4.32'],
                ['name' => 'P', 'pos' => 6.05, 'dim' => '3.26'],
                ['name' => 'O', 'pos' => 9.31, 'dim' => '3.25'],
                ['name' => 'N', 'pos' => 12.56, 'dim' => '4.32'],
                ['name' => 'M', 'pos' => 16.88, 'dim' => '1.74'],
                ['name' => 'L', 'pos' => 18.62, 'dim' => '1.73'],
                ['name' => 'K', 'pos' => 20.35, 'dim' => '4.32'],
                ['name' => 'J', 'pos' => 24.67, 'dim' => '3.25'],
                ['name' => 'I', 'pos' => 27.92, 'dim' => '2.40'],
                ['name' => 'H', 'pos' => 30.32, 'dim' => '1.58'],
                ['name' => 'G', 'pos' => 31.90, 'dim' => '1.75'],
                ['name' => 'F', 'pos' => 33.65, 'dim' => '4.32'],
                ['name' => 'E', 'pos' => 37.97, 'dim' => '3.25'],
                ['name' => 'D', 'pos' => 41.22, 'dim' => '3.26'],
                ['name' => 'C', 'pos' => 44.48, 'dim' => '4.32'],
                ['name' => 'B', 'pos' => 48.80, 'dim' => '1.73'],
                ['name' => 'A', 'pos' => 50.53, 'dim' => ''],
            ],
            'axes_y' => [
                ['name' => '6', 'pos' => 0.00, 'dim' => '2.75'],
                ['name' => '5', 'pos' => 2.75, 'dim' => '3.08'],
                ['name' => '4', 'pos' => 5.825, 'dim' => '2.80'],
                ['name' => '3', 'pos' => 8.625, 'dim' => '3.08'],
                ['name' => '2', 'pos' => 11.70, 'dim' => '2.75'],
                ['name' => '1', 'pos' => 14.45, 'dim' => ''],
            ],
        ];
    }

    public static function strata(): array
    {
        return [
            ['name' => 'Arcilla limosa', 'depth_start' => 0, 'depth_end' => 3.5, 'color' => '#a16207', 'pattern' => 'clay'],
            ['name' => 'Arcillas con gravas', 'depth_start' => 3.5, 'depth_end' => 9.0, 'color' => '#475569', 'pattern' => 'gravel'],
            ['name' => 'Bolos y piedras', 'depth_start' => 9.0, 'depth_end' => 14.5, 'color' => '#3b82f6', 'pattern' => 'gravel'],
            ['name' => 'Arenisca competente', 'depth_start' => 14.5, 'depth_end' => 19.5, 'color' => '#d97706', 'pattern' => 'rock'],
        ];
    }

    public static function piles(): array
    {
        return [
            ['code' => 'Q6', 'number' => 'P74', 'name' => 'Pila Q6', 'axis_x' => 'Q', 'axis_y' => '6', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 1.73, 'y' => 0.00],
            ['code' => 'P6', 'number' => 'P63', 'name' => 'Pila P6', 'axis_x' => 'P', 'axis_y' => '6', 'type' => 'CT1', 'bell_d' => 1.0, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 6.05, 'y' => 0.00],
            ['code' => 'O6', 'number' => 'P62', 'name' => 'Pila O6', 'axis_x' => 'O', 'axis_y' => '6', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 9.31, 'y' => 0.00],
            ['code' => 'N6', 'number' => 'P53', 'name' => 'Pila N6', 'axis_x' => 'N', 'axis_y' => '6', 'type' => 'CT1', 'bell_d' => 1.0, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 12.56, 'y' => 0.00],
            ['code' => 'M6', 'number' => 'P52', 'name' => 'Pila M6', 'axis_x' => 'M', 'axis_y' => '6', 'type' => 'CT1', 'bell_d' => 1.0, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 16.88, 'y' => 0.00],
            ['code' => 'K6', 'number' => 'P43', 'name' => 'Pila K6', 'axis_x' => 'K', 'axis_y' => '6', 'type' => 'CT1', 'bell_d' => 1.0, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 20.35, 'y' => 0.00],
            ['code' => 'J6', 'number' => 'P42', 'name' => 'Pila J6', 'axis_x' => 'J', 'axis_y' => '6', 'type' => 'CT1', 'bell_d' => 1.0, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 24.67, 'y' => 0.00],
            ['code' => 'I6', 'number' => 'P31', 'name' => 'Pila I6', 'axis_x' => 'I', 'axis_y' => '6', 'type' => 'CT1', 'bell_d' => 1.0, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 27.92, 'y' => 0.00],
            ['code' => 'F6', 'number' => 'P23', 'name' => 'Pila F6', 'axis_x' => 'F', 'axis_y' => '6', 'type' => 'CT1', 'bell_d' => 1.0, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 33.65, 'y' => 0.00],
            ['code' => 'E6', 'number' => 'P22', 'name' => 'Pila E6', 'axis_x' => 'E', 'axis_y' => '6', 'type' => 'CT1', 'bell_d' => 1.0, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 37.97, 'y' => 0.00],
            ['code' => 'D6', 'number' => 'P13', 'name' => 'Pila D6', 'axis_x' => 'D', 'axis_y' => '6', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 41.22, 'y' => 0.00],
            ['code' => 'C6', 'number' => 'P12', 'name' => 'Pila C6', 'axis_x' => 'C', 'axis_y' => '6', 'type' => 'CT1', 'bell_d' => 1.0, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 44.48, 'y' => 0.00],
            ['code' => 'B6', 'number' => 'P1', 'name' => 'Pila B6', 'axis_x' => 'B', 'axis_y' => '6', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 48.80, 'y' => 0.00],
            ['code' => 'Q5', 'number' => 'P73', 'name' => 'Pila Q5', 'axis_x' => 'Q-R', 'axis_y' => '5', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 0.88, 'y' => 2.75],
            ['code' => 'P5', 'number' => 'P64', 'name' => 'Pila P5', 'axis_x' => 'P', 'axis_y' => '5', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 6.29, 'y' => 2.75],
            ['code' => 'N5', 'number' => 'P54', 'name' => 'Pila N5', 'axis_x' => 'N', 'axis_y' => '5', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 12.81, 'y' => 2.75],
            ['code' => 'M5', 'number' => 'P51', 'name' => 'Pila M5', 'axis_x' => 'M', 'axis_y' => '5', 'type' => 'CT1', 'bell_d' => 1.0, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 16.28, 'y' => 2.75],
            ['code' => 'K5', 'number' => 'P44', 'name' => 'Pila K5', 'axis_x' => 'K', 'axis_y' => '5', 'type' => 'CT1', 'bell_d' => 1.0, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 20.95, 'y' => 2.75],
            ['code' => 'J5', 'number' => 'P41', 'name' => 'Pila J5', 'axis_x' => 'J', 'axis_y' => '5', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 24.92, 'y' => 2.75],
            ['code' => 'I5', 'number' => 'P32', 'name' => 'Pila I5', 'axis_x' => 'I', 'axis_y' => '5', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 28.55, 'y' => 2.75],
            ['code' => 'G5', 'number' => 'P30', 'name' => 'Pila G5', 'axis_x' => 'G', 'axis_y' => '5', 'type' => 'CT1', 'bell_d' => 1.0, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 32.60, 'y' => 2.75],
            ['code' => 'F5', 'number' => 'P24', 'name' => 'Pila F5', 'axis_x' => 'F', 'axis_y' => '5', 'type' => 'CT1', 'bell_d' => 1.0, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 33.05, 'y' => 2.75],
            ['code' => 'E5', 'number' => 'P21', 'name' => 'Pila E5', 'axis_x' => 'E', 'axis_y' => '5', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 37.72, 'y' => 2.75],
            ['code' => 'C5', 'number' => 'P11', 'name' => 'Pila C5', 'axis_x' => 'C', 'axis_y' => '5', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 44.24, 'y' => 2.75],
            ['code' => 'A5', 'number' => 'P2', 'name' => 'Pila A5', 'axis_x' => 'A-B', 'axis_y' => '5', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 49.65, 'y' => 2.75],
            ['code' => 'R4', 'number' => 'P72', 'name' => 'Pila R4', 'axis_x' => 'R-Q', 'axis_y' => '4', 'type' => 'CT4', 'bell_d' => 1.6, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 0.50, 'y' => 5.825],
            ['code' => 'P4', 'number' => 'P65', 'name' => 'Pila P4', 'axis_x' => 'P', 'axis_y' => '4', 'type' => 'CT4', 'bell_d' => 1.6, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 6.29, 'y' => 5.825],
            ['code' => 'O4', 'number' => 'P61', 'name' => 'Pila O4', 'axis_x' => 'O', 'axis_y' => '4', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 9.41, 'y' => 5.825],
            ['code' => 'N4', 'number' => 'P55', 'name' => 'Pila N4', 'axis_x' => 'N', 'axis_y' => '4', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 12.81, 'y' => 5.825],
            ['code' => 'LK4', 'number' => 'P45', 'name' => 'Pila LK4', 'axis_x' => 'L-K', 'axis_y' => '4', 'type' => 'CT3', 'bell_d' => 1.5, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 19.48, 'y' => 5.825],
            ['code' => 'J4', 'number' => 'P40', 'name' => 'Pila J4', 'axis_x' => 'J', 'axis_y' => '4', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 24.92, 'y' => 5.825],
            ['code' => 'IH4', 'number' => 'P33', 'name' => 'Pila IH4', 'axis_x' => 'I-H', 'axis_y' => '4', 'type' => 'CT1', 'bell_d' => 1.0, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 29.12, 'y' => 5.825],
            ['code' => 'G4', 'number' => 'P25', 'name' => 'Pila G4', 'axis_x' => 'G', 'axis_y' => '4', 'type' => 'CT3', 'bell_d' => 1.5, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 31.90, 'y' => 5.825],
            ['code' => 'E4', 'number' => 'P20', 'name' => 'Pila E4', 'axis_x' => 'E', 'axis_y' => '4', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 37.72, 'y' => 5.825],
            ['code' => 'D4', 'number' => 'P14', 'name' => 'Pila D4', 'axis_x' => 'D', 'axis_y' => '4', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 41.12, 'y' => 5.825],
            ['code' => 'C4', 'number' => 'P10', 'name' => 'Pila C4', 'axis_x' => 'C', 'axis_y' => '4', 'type' => 'CT4', 'bell_d' => 1.6, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 44.24, 'y' => 5.825],
            ['code' => 'A4', 'number' => 'P3', 'name' => 'Pila A4', 'axis_x' => 'A-B', 'axis_y' => '4', 'type' => 'CT4', 'bell_d' => 1.6, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 50.03, 'y' => 5.825],
            ['code' => 'R3', 'number' => 'P71', 'name' => 'Pila R3', 'axis_x' => 'R-Q', 'axis_y' => '3', 'type' => 'CT4', 'bell_d' => 1.6, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 0.50, 'y' => 8.625],
            ['code' => 'P3', 'number' => 'P66', 'name' => 'Pila P3', 'axis_x' => 'P', 'axis_y' => '3', 'type' => 'CT4', 'bell_d' => 1.6, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 6.29, 'y' => 8.625],
            ['code' => 'O3', 'number' => 'P60', 'name' => 'Pila O3', 'axis_x' => 'O', 'axis_y' => '3', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 9.41, 'y' => 8.625],
            ['code' => 'N3', 'number' => 'P56', 'name' => 'Pila N3', 'axis_x' => 'N', 'axis_y' => '3', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 12.81, 'y' => 8.625],
            ['code' => 'LK3', 'number' => 'P46', 'name' => 'Pila LK3', 'axis_x' => 'L-K', 'axis_y' => '3', 'type' => 'CT3', 'bell_d' => 1.5, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 19.48, 'y' => 8.625],
            ['code' => 'J3', 'number' => 'P39', 'name' => 'Pila J3', 'axis_x' => 'J', 'axis_y' => '3', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 24.92, 'y' => 8.625],
            ['code' => 'IH3', 'number' => 'P34', 'name' => 'Pila IH3', 'axis_x' => 'I-H', 'axis_y' => '3', 'type' => 'CT1', 'bell_d' => 1.0, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 29.12, 'y' => 8.625],
            ['code' => 'G3', 'number' => 'P26', 'name' => 'Pila G3', 'axis_x' => 'G', 'axis_y' => '3', 'type' => 'CT3', 'bell_d' => 1.5, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 31.90, 'y' => 8.625],
            ['code' => 'E3', 'number' => 'P19', 'name' => 'Pila E3', 'axis_x' => 'E', 'axis_y' => '3', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 37.72, 'y' => 8.625],
            ['code' => 'D3', 'number' => 'P15', 'name' => 'Pila D3', 'axis_x' => 'D', 'axis_y' => '3', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 41.12, 'y' => 8.625],
            ['code' => 'C3', 'number' => 'P9', 'name' => 'Pila C3', 'axis_x' => 'C', 'axis_y' => '3', 'type' => 'CT4', 'bell_d' => 1.6, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 44.24, 'y' => 8.625],
            ['code' => 'A3', 'number' => 'P4', 'name' => 'Pila A3', 'axis_x' => 'A-B', 'axis_y' => '3', 'type' => 'CT4', 'bell_d' => 1.6, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 50.03, 'y' => 8.625],
            ['code' => 'Q2', 'number' => 'P70', 'name' => 'Pila Q2', 'axis_x' => 'Q-R', 'axis_y' => '2', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 0.88, 'y' => 11.70],
            ['code' => 'P2', 'number' => 'P67', 'name' => 'Pila P2', 'axis_x' => 'P', 'axis_y' => '2', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 6.29, 'y' => 11.70],
            ['code' => 'N2', 'number' => 'P57', 'name' => 'Pila N2', 'axis_x' => 'N', 'axis_y' => '2', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 12.81, 'y' => 11.70],
            ['code' => 'M2', 'number' => 'P50', 'name' => 'Pila M2', 'axis_x' => 'M', 'axis_y' => '2', 'type' => 'CT1', 'bell_d' => 1.0, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 16.28, 'y' => 11.70],
            ['code' => 'K2', 'number' => 'P47', 'name' => 'Pila K2', 'axis_x' => 'K', 'axis_y' => '2', 'type' => 'CT1', 'bell_d' => 1.0, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 20.95, 'y' => 11.70],
            ['code' => 'J2', 'number' => 'P38', 'name' => 'Pila J2', 'axis_x' => 'J', 'axis_y' => '2', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 24.92, 'y' => 11.70],
            ['code' => 'I2', 'number' => 'P35', 'name' => 'Pila I2', 'axis_x' => 'I', 'axis_y' => '2', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 28.55, 'y' => 11.70],
            ['code' => 'G2', 'number' => 'P29', 'name' => 'Pila G2', 'axis_x' => 'G', 'axis_y' => '2', 'type' => 'CT1', 'bell_d' => 1.0, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 32.60, 'y' => 11.70],
            ['code' => 'F2', 'number' => 'P27', 'name' => 'Pila F2', 'axis_x' => 'F', 'axis_y' => '2', 'type' => 'CT1', 'bell_d' => 1.0, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 33.05, 'y' => 11.70],
            ['code' => 'E2', 'number' => 'P18', 'name' => 'Pila E2', 'axis_x' => 'E', 'axis_y' => '2', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 37.72, 'y' => 11.70],
            ['code' => 'C2', 'number' => 'P8', 'name' => 'Pila C2', 'axis_x' => 'C', 'axis_y' => '2', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 44.24, 'y' => 11.70],
            ['code' => 'A2', 'number' => 'P5', 'name' => 'Pila A2', 'axis_x' => 'A-B', 'axis_y' => '2', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 49.65, 'y' => 11.70],
            ['code' => 'Q1', 'number' => 'P69', 'name' => 'Pila Q1', 'axis_x' => 'Q', 'axis_y' => '1', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 1.73, 'y' => 14.45],
            ['code' => 'P1', 'number' => 'P68', 'name' => 'Pila P1', 'axis_x' => 'P', 'axis_y' => '1', 'type' => 'CT1', 'bell_d' => 1.0, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 6.05, 'y' => 14.45],
            ['code' => 'O1', 'number' => 'P59', 'name' => 'Pila O1', 'axis_x' => 'O', 'axis_y' => '1', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 9.31, 'y' => 14.45],
            ['code' => 'N1', 'number' => 'P58', 'name' => 'Pila N1', 'axis_x' => 'N', 'axis_y' => '1', 'type' => 'CT1', 'bell_d' => 1.0, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 12.56, 'y' => 14.45],
            ['code' => 'M1', 'number' => 'P49', 'name' => 'Pila M1', 'axis_x' => 'M', 'axis_y' => '1', 'type' => 'CT1', 'bell_d' => 1.0, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 16.88, 'y' => 14.45],
            ['code' => 'K1', 'number' => 'P48', 'name' => 'Pila K1', 'axis_x' => 'K', 'axis_y' => '1', 'type' => 'CT1', 'bell_d' => 1.0, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 20.35, 'y' => 14.45],
            ['code' => 'J1', 'number' => 'P37', 'name' => 'Pila J1', 'axis_x' => 'J', 'axis_y' => '1', 'type' => 'CT1', 'bell_d' => 1.0, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 24.67, 'y' => 14.45],
            ['code' => 'I1', 'number' => 'P36', 'name' => 'Pila I1', 'axis_x' => 'I', 'axis_y' => '1', 'type' => 'CT1', 'bell_d' => 1.0, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 27.92, 'y' => 14.45],
            ['code' => 'F1', 'number' => 'P28', 'name' => 'Pila F1', 'axis_x' => 'F', 'axis_y' => '1', 'type' => 'CT1', 'bell_d' => 1.0, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 33.65, 'y' => 14.45],
            ['code' => 'E1', 'number' => 'P17', 'name' => 'Pila E1', 'axis_x' => 'E', 'axis_y' => '1', 'type' => 'CT1', 'bell_d' => 1.0, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 37.97, 'y' => 14.45],
            ['code' => 'D1', 'number' => 'P16', 'name' => 'Pila D1', 'axis_x' => 'D', 'axis_y' => '1', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 41.22, 'y' => 14.45],
            ['code' => 'C1', 'number' => 'P7', 'name' => 'Pila C1', 'axis_x' => 'C', 'axis_y' => '1', 'type' => 'CT1', 'bell_d' => 1.0, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 44.48, 'y' => 14.45],
            ['code' => 'B1', 'number' => 'P6', 'name' => 'Pila B1', 'axis_x' => 'B', 'axis_y' => '1', 'type' => 'CT2', 'bell_d' => 1.4, 'shaft_d' => 1.0, 'casing_d' => 1.2, 'x' => 48.80, 'y' => 14.45],
        ];
    }
}
