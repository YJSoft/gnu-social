# Installation

This is a [fork](https://github.com/YJSoft/gnu-social), so report any problem with it [there](https://github.com/YJSoft/gnu-social/issues).

With the packages or [Docker](https://www.docker.com/) there's less to configure by hand. GNU social is comprised of a variety of different services, such as a webserver, a
PHP execution environment, a database, etc. You may choose to use all, some, or none of these
services in Docker containers.

Pick one of the following installation methods:

 - [Packages for Debian and Arch Linux](./install/packages.md)
 - [Docker image](./install/docker_image.md)
 - [Install with Docker from the code](./install/docker_shell.md)
 - [Install without Docker with shell access](./install/no_docker_shell.md)

Installation with Docker without shell access, such as in some shared hosting environments is
possible by configuring social locally and copying the files over, however this is not a supported
configuration.