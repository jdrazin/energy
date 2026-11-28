<?php
declare(strict_types=1);
namespace Src;
use Exception;
use GuzzleHttp\Exception\GuzzleException;

require_once __DIR__ . '/../vendor/autoload.php';

/*
 * woken by crontab every 5 mins
 *
 * Steps:
 *
 * + energy model: get current solar generation
 *
 * + weather API: get present to next 24 hours
 *   - temperature (celsius)         - Tf
 *
 * + solcast API: get solar forecase for next 24 hours
 *   - cloud cover                   - cf
 *
 * + GivEnergy AIO: log powers
 *   - grid (kW)                     - g
 *   - solar generation (kW)         - s
 *   - load (kW)                     - l
 *   - battery charge level (kWh)    - B
 *
 * + energy model: get current solar generation
 *
 * + openenergymonitor: log last time slot
 *   - heating power (kW)            - h
 *   - outside temperature (celsius) - Ta
 *
 * + calibrate solar generation model
 *
 */

error_reporting(E_ALL);
set_time_limit(36000);
ini_set('mysql.connect_timeout', '36000');
ini_set('max_execution_time', '36000');
ini_set('mysql.connect_timeout','36000');

const ENABLED                               = true,                                // execute if enabled
      DEBUG                                 = false,                                // debug: disables cron and semaphore single thread control
      DEBUG_MINIMISER                       = false,                               // limits debugging to optimiser
      DEBUG_OPTIMISATION_COMMAND_NAME       = '2026-11-28T010135Z',                // use if not empty
      DEBUG_ECHO_SOLUTION_TO_CONSOLE        = true,                                // display optimisation console
      ARGS                                  = ['CRON' => 1],
      INITIALISE_ON_EXCEPTION               = false,
      ACTIVE_TARIFF_COMBINATION_ONLY        = false,                               // limit optimisation to active tariff
      EMAIL_ON_ERROR                        = true;                                // sends e-mail on error when not in debug

if (ENABLED) {
    try {
        if (!DEBUG) {
            if (file_exists($pid_filename = Root::PATH_PROJECT . Root::FOLDER_PIDS . basename(__FILE__, '.php') . '.pid')) {
                echo 'Cannot start: semaphore exists';
                exit(1);
            }
            else {
                file_put_contents($pid_filename, getmypid());
            }
        }
        $cron = (strtolower(trim($argv[ARGS['CRON']] ?? '')) == 'cron');
        if (($cron && !DEBUG) || !$cron) {
            (new Octopus())->traverseTariffs($cron);       // traverse all tariffs
        }
        if (!DEBUG) {
            if (!unlink($pid_filename)) {
                throw new Exception('Cannot delete semaphore: ' . $pid_filename);
            }
        }
        if (DEBUG) {
            echo 'Done';
        }
        exit(0);
    }
    catch (exception $e) {
        $message = $e->getMessage();
        $root = new Root();
        $root->logDb('MESSAGE', $message, null, 'FATAL');
        if (EMAIL_ON_ERROR) {
            (new SMTPEmail())->email([
                                        'subject'  => 'EnergyController: Error',
                                        'html'     => false,
                                        'bodyHTML' => $message,
                                        'bodyAlt'  => strip_tags($message)
                                    ]);
        }
        $root->logDb('MESSAGE', $message,  null, 'FATAL');
        if (DEBUG) {
            echo $message . PHP_EOL;
        }
        if (INITIALISE_ON_EXCEPTION) {
            $root->logDb('MESSAGE', 'Attempting to initialise ...', null, 'NOTICE');
            (new GivEnergy())->initialise(true);              // set charge discharge blocks
            $root->logDb('MESSAGE', '... initialise done', null, 'NOTICE');
        }
        exit(1);
    }
    catch (GuzzleException $e) {
        $message = $e->getMessage();
        (new Root())->logDb('MESSAGE', $message, null, 'FATAL');
        if (DEBUG) {
            echo $message . PHP_EOL;
        }
        exit(1);
    }
}
