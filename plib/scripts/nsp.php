<?php

/**
 * Every 5 minutes: the lists of the zones that name the secondary DNS of NSP, sent when they changed.
 */
pm_Context::init('esapanel');

Modules_Esapanel_Runner::runNsp();
