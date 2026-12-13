--TEST--
Dawdle loads without enabling profiling outside the controller
--ENV--
DAWDLE_PIPE=not-a-descriptor
--FILE--
<?php
var_dump(extension_loaded('dawdle'));
var_dump(phpversion('dawdle'));
?>
--EXPECT--
bool(true)
string(5) "0.2.0"
