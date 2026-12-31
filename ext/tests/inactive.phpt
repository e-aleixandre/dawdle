--TEST--
Dawdle loads without enabling profiling outside the controller
--ENV--
DAWDLE_SPOOL_DIR=/nonexistent
DAWDLE_SPOOL_ID=0:0
--FILE--
<?php
var_dump(extension_loaded('dawdle'));
var_dump(phpversion('dawdle'));
?>
--EXPECT--
bool(true)
string(6) "0.10.0"
