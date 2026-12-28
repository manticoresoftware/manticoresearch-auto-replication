### Local development

Create `index.php` file for local debug

```php

require('vendor/autoload.php');


$labels = [
    'app.kubernetes.io/component' => 'worker',
    'app.kubernetes.io/instance' => 'helm',
];

$api = new ApiClient();
$api->setApiUrl('http://localhost:8080');
$api->setNamespace('helm');
$api->setMode(ApiClient::DEV_MODE);

```

Run k8s proxy 
```
kubectl proxy --port=8080
```

### Galera cluster options

Call `setClusterOptions()` before `createCluster()` or `joinCluster()` to pass Galera options to Manticore:

```php
$connector->setClusterOptions('gcache.size=16G;gcache.recover=yes');
$connector->createCluster(); // Or: $connector->joinCluster($host);
```

The default empty string preserves the existing SQL queries. Options are applied only when a cluster is created or a node joins; setting them does not change an existing cluster, and `joinCluster()` skips the query when the node is already a member.
