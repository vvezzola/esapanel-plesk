<?php

/**
 * The scheduled synchronization: every connected Esapanel follows Plesk.
 */
pm_Context::init('esapanel');

Modules_Esapanel_Runner::runAll();
