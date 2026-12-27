<?php

/*
 * Words a provider puts in front of the customer: the labels of lists a
 * network offers (SupportsOptions). Error messages are not here — those
 * stay in English, like every other provider exception.
 */
return [

    // Who may see a video, in the words TikTok's own composer uses.
    'privacy_levels' => [
        'PUBLIC_TO_EVERYONE' => 'Everyone',
        'MUTUAL_FOLLOW_FRIENDS' => 'Friends (people you follow back)',
        'FOLLOWER_OF_CREATOR' => 'Followers',
        'SELF_ONLY' => 'Only me',
    ],

];
