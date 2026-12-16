<?php

/**
 * Every minute: the lists of the domains chosen for the secondary DNS of NSP, sent when they changed.
 */
pm_Context::init('esapanel');

Modules_Esapanel_Runner::runNsp();
