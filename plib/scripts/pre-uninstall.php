<?php

/**
 * Before the removal: no more scheduled tasks. What was created in the Esapanel stays there.
 */
pm_Context::init('esapanel');

pm_Scheduler::getInstance()->removeAllTasks();
