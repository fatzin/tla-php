<?php
echo date_create("2020-01-01")->format("Y"), timezone_open("UTC")->getName(), "\n";
