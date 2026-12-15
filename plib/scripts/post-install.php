<?php

/**
 * After the installation: the synchronization every 5 minutes.
 */
pm_Context::init('esapanel');

$scheduler = pm_Scheduler::getInstance();
$scheduler->removeAllTasks();

$task = new pm_Scheduler_Task();
$task->setSchedule(['minute' => '*/5', 'hour' => '*', 'dom' => '*', 'month' => '*', 'dow' => '*']);
$task->setCmd('sync.php');
$scheduler->putTask($task);
