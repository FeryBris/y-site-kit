<?php

namespace YSiteKit\Media;

/** Where a media file is in the upload pipeline (media_files.status). */
enum MediaStatus: string
{
    case Created = 'created';
    case Stored = 'stored';
    case Hashed = 'hashed';

    case Processing = 'processing';
    case Completed = 'completed';

    case Failed = 'failed';
}
