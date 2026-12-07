<?php
/**
 * Rollback ordering contract.
 *
 * @package StageBridge
 */

namespace StageBridge\Kernel\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * An adapter whose resources depend on other resources being in place, such
 * as switching a plugin on, which needs the plugin's files.
 *
 * A deployment removes such a resource before what it depends on, so a
 * rollback that puts both back must restore it after every other restore.
 * Removals of created resources still run after all restores, latest first.
 * The forward order of a deployment is not affected.
 */
interface RestoredLast extends ResourceAdapter {
}
