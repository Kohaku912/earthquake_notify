<?php
return [
  'routes' => [
    [
      'name' => 'page#adminDashboard',
      'url' => '/admin/dashboard',
      'verb' => 'GET',
      'controller' => 'PageController',
      'action' => 'adminDashboard',
    ],
    [
      'name' => 'api#listUsers',
      'url' => '/api/users',
      'verb' => 'GET',
      'controller' => 'ApiController',
      'action' => 'listUsers',
    ],
    [
      'name' => 'api#getNotificationLogs',
      'url' => '/api/logs',
      'verb' => 'GET',
      'controller' => 'ApiController',
      'action' => 'getNotificationLogs',
    ],
    // confirm route: 必要ならコントローラを指定
    [
      'name' => 'api#setStatusLink',
      'url'  => '/confirm/{status}',
      'verb' => 'GET',
      'controller' => 'ApiController',
      'action' => 'setStatusLink',
    ],
    [
      'name' => 'api#sendEarthquakeNotification',
      'url' => '/api/sendEarthquakeNotification',
      'verb' => 'POST',
      'controller' => 'ApiController',
      'action' => 'sendEarthquakeNotification',
    ],
    [
      'name' => 'api#setStatus',
      'url' => '/api/users/{uid}/status',
      'verb' => 'POST',
      'controller' => 'ApiController',
      'action' => 'setStatus',
    ],
    [
      'name' => 'api#setStatuses',
      'url' => '/api/users/status',
      'verb' => 'POST',
      'controller' => 'ApiController',
      'action' => 'setStatuses',
    ],
    [
      'name' => 'api#notify',
      'url' => '/api/notify',
      'verb' => 'POST',
      'controller' => 'EarthquakeController',
      'action' => 'sendEarthquakeNotification',
    ],
    [
      'name' => 'api#sendTrainingNotification',
      'url' => '/api/training',
      'verb' => 'POST',
      'controller' => 'EarthquakeController',
      'action' => 'sendTrainingNotification',
    ],
    [
      'name' => 'admin#getSettings',
      'url'  => '/admin/get',
      'verb' => 'GET',
      'controller' => 'AdminController',
      'action' => 'getSettings',
    ],
    [
      'name' => 'admin#saveSettings',
      'url'  => '/admin/save',
      'verb' => 'POST',
      'controller' => 'AdminController',
      'action' => 'saveSettings',
    ],
    [
      'name' => 'warnings#getYahooWarnings', 
      'url' => '/api/getYahooWarnings', 
      'verb' => 'GET', 
      'class' => 'WarningsController', 
      'method' => 'getYahooWarnings'
    ],
  ]
];
