<?php

declare(strict_types=1);

function backlane(): \Backlane\Queue
{
    return \Backlane\Plugin::queue();
}
