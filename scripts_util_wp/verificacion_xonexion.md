
Verificar conexion de  php db

```shell
php -r "
try {
    \$pdo = new PDO('mysql:host=mariadb;dbname=rog_web', 'rog_web', 'cesar203');
    echo '✅ Conexión OK' . PHP_EOL;
} catch (PDOException \$e) {
    echo '❌ ' . \$e->getMessage() . PHP_EOL;
}
"
```

```shell
php -r "
try {
    \$pdo = new PDO('mysql:host=rogpe-mariadb;dbname=rog_web', 'root', 'Ccesar203');
    echo '✅ Conexión OK' . PHP_EOL;
} catch (PDOException \$e) {
    echo '❌ ' . \$e->getMessage() . PHP_EOL;
}
"

```


```shell
php -r "
try {
    \$pdo = new PDO('mysql:host=192.168.0.65;dbname=rog_web', 'root', 'Ccesar203');
    echo '✅ Conexión OK' . PHP_EOL;
} catch (PDOException \$e) {
    echo '❌ ' . \$e->getMessage() . PHP_EOL;
}
"



```shell
php -r "
try {
    \$pdo = new PDO('mysql:host=192.168.0.65;dbname=java_quarz', 'root', 'Ccesar203');
    echo '✅ Conexión OK' . PHP_EOL;
} catch (PDOException \$e) {
    echo '❌ ' . \$e->getMessage() . PHP_EOL;
}
"

```



Ccesar203