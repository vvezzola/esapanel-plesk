<?php

/**
 * After the installation and every update: the synchronization every 5 minutes, the lists of NSP every 5 minutes.
 */
pm_Context::init('esapanel');

$scheduler = pm_Scheduler::getInstance();
$scheduler->removeAllTasks();

$task = new pm_Scheduler_Task();
$task->setSchedule(['minute' => '*/5', 'hour' => '*', 'dom' => '*', 'month' => '*', 'dow' => '*']);
$task->setCmd('sync.php');
$scheduler->putTask($task);

$task = new pm_Scheduler_Task();
$task->setSchedule(['minute' => '*/5', 'hour' => '*', 'dom' => '*', 'month' => '*', 'dow' => '*']);
$task->setCmd('nsp.php');
$scheduler->putTask($task);
