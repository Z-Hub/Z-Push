Name:       z-push
Version:    1.0.0
Release:    1
Summary:    An implementation of Microsoft's ActiveSync protocol
Group:      Productivity/Networking/Email/Utilities
License:    AGPL-3.0
BuildArch:  noarch
URL:        https://z-push.org/
Source:     %name-%version.tar.gz
BuildRoot:  %_tmppath/%name-%version-build
%define zpush_dir %_datadir/z-push

%if 0%{?suse_version}
    %define apache_dir %_sysconfdir/apache2
%else
    %define apache_dir %_sysconfdir/httpd
%endif

%description
Z-push is an implementation of the ActiveSync protocol which is used 'over-the-air' for multi platform ActiveSync devices. Devices supported are including Windows Mobile, Android, iPhone, and Nokia. With Z-push any groupware can be connected and synced with these devices.

%package -n %name-common
Summary:    Z-Push core package
Group:      Productivity/Networking/Email/Utilities

Requires:   php-soap
Requires:   php-mbstring
Requires:   php-xml
%if 0%{?suse_version}
Requires:   php >= 8.3
Requires:   php-posix
Requires(pre): shadow
%else
Requires:   php(language) >= 8.3
Requires:   php-cli
Requires:   php-process
%endif
Requires(pre):  %_sbindir/groupadd
%description -n %name-common
Z-push is an implementation of the ActiveSync protocol which is used 'over-the-air' for multi platform ActiveSync devices. Devices supported are including Windows Mobile, Android, iPhone, and Nokia. With Z-push any groupware can be connected and synced with these devices.

# CALDAV
%package -n %name-backend-caldav
Summary:    Z-Push caldav backend
Group:      Productivity/Networking/Email/Utilities
Requires:   %name-common = %version
Requires:   php-awl
Requires:   php-curl
Requires:   php-xml

Provides:   %name-backend

%description -n %name-backend-caldav
Backend for Z-Push, that adds the ability to connect to a caldav server

# CARDDAV
%package -n %name-backend-carddav
Summary:    Z-Push carddav backend
Group:      Productivity/Networking/Email/Utilities
Requires:   %name-common = %version
Requires:   php-curl
Requires:   php-xml
Provides:   %name-backend

%description -n %name-backend-carddav
Backend for Z-Push, that adds the ability to connect to a carddav server

# COMBINED
%package -n %name-backend-combined
Summary:    Z-Push combined backend
Group:      Productivity/Networking/Email/Utilities
Requires:   %name-common = %version
Provides:   %name-backend

%description -n %name-backend-combined
Backend for Z-Push, that adds the ability to combine backends.

# IMAP
%package -n %name-backend-imap
Summary:    Z-Push imap backend
Group:      Productivity/Networking/Email/Utilities
Requires:   %name-common = %version
# The bundled php-imap2 library is used when PHP's imap extension is not installed
Recommends: php-imap
Provides:   %name-backend

%description -n %name-backend-imap
Backend for Z-Push, that adds the ability to connect to a imap server.
Uses PHP's imap extension when it is installed, otherwise the bundled php-imap2 library.

# LDAP
%package -n %name-backend-ldap
Summary:    Z-Push ldap backend
Group:      Productivity/Networking/Email/Utilities
Requires:   %name-common = %version
Requires:   php-ldap
Provides:   %name-backend

%description -n %name-backend-ldap
Backend for Z-Push, that adds the ability to connect to a ldap server

# IPC SHARED MEMORY
%package -n %name-ipc-sharedmemory
Summary:    Z-Push ipc shared memory provider
Group:      Productivity/Networking/Email/Utilities
Requires:   %name-common = %version
Requires:   php-sysvshm
Requires:   php-sysvsem
Requires:   php-pcntl

%description -n %name-ipc-sharedmemory
Provider for Z-Push, that adds the ability to use ipc shared memory

# IPC MEMCACHED
%package -n %name-ipc-memcached
Summary:    Z-Push ipc memcached provider
Group:      Productivity/Networking/Email/Utilities
Requires:   %name-common = %version
Requires:   memcached
%if 0%{?suse_version}
Requires:   php-memcached
%else
Requires:   php-pecl-memcached
%endif

%description -n %name-ipc-memcached
Provider for Z-Push, that adds the ability to use ipc memcached

# GALSEARCH LDAP
%package -n %name-galsearch-ldap
Summary:    Z-Push ldap search backend
Group:      Productivity/Networking/Email/Utilities
Requires:   %name-common = %version
Requires:   php-ldap
Provides:   %name-backend

%description -n %name-galsearch-ldap
Backend for Z-Push, that adds the ability to search a ldap server

# STATE SQL
%package -n %name-state-sql
Summary:    Z-Push SQL state backend
Group:      Productivity/Networking/Email/Utilities
Requires:   %name-common = %version
Requires:   php-pdo
Requires:   (php-mysqlnd or php-pgsql)

%description -n %name-state-sql
Backend for Z-Push, that adds the ability to save states in a MySQL/MariaDB or PostgreSQL database

# AUTODISCOVER
%package -n %name-autodiscover
Summary:    Z-Push autodiscover
Group:      Productivity/Networking/Email/Utilities
Requires:   %name-common = %version
Requires:   php-xml
Requires:   %name-backend

%description -n %name-autodiscover
Autodiscover for Z-Push backends

# CONFIG
%package -n %name-config-apache
Summary:    Z-Push apache configuration
Group:      Productivity/Networking/Email/Utilities
Requires:   %name-common = %version
%if 0%{?suse_version}
Requires:   apache2
Requires:   mod_php_any
%else
Requires:   httpd
%endif

%description -n %name-config-apache
Z-push apache configuration files

%package -n %name-config-apache-autodiscover
Summary:    Z-Push autodiscover apache configuration
Group:      Productivity/Networking/Email/Utilities
Requires:   %name-autodiscover = %version
%if 0%{?suse_version}
Requires:   apache2
Requires:   mod_php_any
%else
Requires:   httpd
%endif

%description -n %name-config-apache-autodiscover
Z-push autodiscover apache configuration files

# CONFIG NGINX
%package -n %name-config-nginx
Summary:    Z-Push nginx configuration
Group:      Productivity/Networking/Email/Utilities
Requires:   nginx

%description -n %name-config-nginx
Z-push nginx configuration files

%prep
%setup -q

%build

%install
b="%buildroot";
bdir="$b/%zpush_dir/backend";
cdir="$b/%_sysconfdir/z-push";

mkdir -p "$b/%zpush_dir"
cp -a src/* "$b/%zpush_dir/"
rm -f "$b/%zpush_dir/"{INSTALL,LICENSE}

# COMMON
mkdir -p "$b/%_sysconfdir/z-push";

mv "$b/%zpush_dir/config.php" "$cdir/z-push.conf.php";
ln -s "%_sysconfdir/z-push/z-push.conf.php" "$b/%zpush_dir/config.php";

mv "$b/%zpush_dir/policies.ini" "$cdir/policies.ini";
ln -s "%_sysconfdir/z-push/policies.ini" "$b/%zpush_dir/policies.ini";

mkdir -p "$b/%_sbindir"
ln -s "%zpush_dir/z-push-admin.php" "$b/%_sbindir/z-push-admin";
ln -s "%zpush_dir/z-push-top.php" "$b/%_sbindir/z-push-top";

mkdir -p "$b/%_localstatedir/lib/z-push";
mkdir -p "$b/%_localstatedir/log/z-push";
mkdir -p "$b/%_sysconfdir/logrotate.d";
install -Dpm 644 config/z-push-rhel.lr \
    "$b/%_sysconfdir/logrotate.d/z-push.lr"

# CALDAV
mv "$bdir/caldav/config.php" "$cdir/caldav.conf.php";
ln -s "%_sysconfdir/z-push/caldav.conf.php" "$bdir/caldav/config.php";

# CARDDAV
mv "$bdir/carddav/config.php" "$cdir/carddav.conf.php";
ln -s "%_sysconfdir/z-push/carddav.conf.php" "$bdir/carddav/config.php";

# COMBINED
mv "$bdir/combined/config.php" "$cdir/combined.conf.php";
ln -s "%_sysconfdir/z-push/combined.conf.php" "$bdir/combined/config.php";

# IMAP
mv "$bdir/imap/config.php" "$cdir/imap.conf.php";
ln -s "%_sysconfdir/z-push/imap.conf.php" "$bdir/imap/config.php";

# LDAP
mv "$bdir/ldap/config.php" "$cdir/ldap.conf.php";
ln -s "%_sysconfdir/z-push/ldap.conf.php" "$bdir/ldap/config.php";

# KOPANO (not packaged)
rm -rf "$bdir/kopano"

# MEMCACHED
mv "$bdir/ipcmemcached/config.php" "$cdir/memcached.conf.php";
ln -s "%_sysconfdir/z-push/memcached.conf.php" "$bdir/ipcmemcached/config.php";

# GALSEARCH LDAP
mv "$bdir/searchldap/config.php" "$cdir/galsearch-ldap.conf.php";
ln -s "%_sysconfdir/z-push/galsearch-ldap.conf.php" "$bdir/searchldap/config.php";

# STATE SQL
mv "$bdir/sqlstatemachine/config.php" "$cdir/state-sql.conf.php";
ln -s "%_sysconfdir/z-push/state-sql.conf.php" "$bdir/sqlstatemachine/config.php";

mkdir -p "$b/%zpush_dir/tools"
cp -a tools/migrate-filestates-to-db.php "$b/%zpush_dir/tools/"

# AUTODISCOVER
mv "$b/%zpush_dir/autodiscover/config.php" "$cdir/autodiscover.conf.php";
ln -s "%_sysconfdir/z-push/autodiscover.conf.php" "$b/%zpush_dir/autodiscover/config.php";

# APACHE
mkdir -p "$b/%apache_dir/conf.d";
install -Dpm 644 config/apache2/z-push.conf \
    "$b/%apache_dir/conf.d/z-push.conf";
install -Dpm 644 config/apache2/z-push-autodiscover.conf \
    "$b/%apache_dir/conf.d/z-push-autodiscover.conf";

# NGINX
mkdir -p "$b/%_sysconfdir/nginx/sites-available/";
mkdir -p "$b/%_sysconfdir/nginx/snippets/";
install -Dpm 644 config/nginx/z-push.conf "$b/%_sysconfdir/nginx/sites-available/z-push.conf";
install -Dpm 644 config/nginx/z-push-autodiscover.conf "$b/%_sysconfdir/nginx/snippets/z-push-autodiscover.conf";
install -Dpm 644 config/nginx/z-push-php.conf "$b/%_sysconfdir/nginx/snippets/z-push-php.conf";

# MANPAGES
mkdir -p "$b/%_mandir/man8"
cp man/z-push-admin.8 man/z-push-top.8 "$b/%_mandir/man8"

%pre -n %name-common
%_bindir/getent group z-push > /dev/null || %_sbindir/groupadd -r z-push
%_bindir/getent passwd apache > /dev/null && %_sbindir/usermod -a -G z-push apache
%_bindir/getent passwd wwwrun > /dev/null && %_sbindir/usermod -a -G z-push wwwrun
%_bindir/getent passwd nginx > /dev/null && %_sbindir/usermod -a -G z-push nginx
%_bindir/getent passwd lighttpd > /dev/null && %_sbindir/usermod -a -G z-push lighttpd
exit 0

%post -n %name-config-apache
%if 0%{?suse_version}
    service apache2 reload || true
%else
    service httpd reload || true
%endif

%post -n %name-config-apache-autodiscover
%if 0%{?suse_version}
    a2enmod alias || true
    service apache2 reload || true
%else
    service httpd reload || true
%endif

%post -n %name-config-nginx
echo "Edit %_sysconfdir/nginx/sites-available/z-push.conf, enable it and reload nginx."

%postun -n %name-config-apache
%if 0%{?suse_version}
    service apache2 reload || true
%else
    service httpd reload || true
%endif

%postun -n %name-config-apache-autodiscover
%if 0%{?suse_version}
    service apache2 reload || true
%else
    service httpd reload || true
%endif

%postun -n %name-config-nginx
service nginx reload || true

# COMMON
%files -n %name-common
%defattr(-, root, root)
%dir %_sysconfdir/z-push

%config(noreplace) %attr(0640,root,z-push) %_sysconfdir/z-push/policies.ini
%config(noreplace) %attr(0640,root,z-push) %_sysconfdir/z-push/z-push.conf.php

%config(noreplace) %attr(0640,root,root) %_sysconfdir/logrotate.d/z-push.lr

%exclude %zpush_dir/backend
%exclude %zpush_dir/autodiscover
%exclude %zpush_dir/tools/migrate-filestates-to-db.php
%zpush_dir/
%doc src/LICENSE

%attr(770,root,z-push) %dir %_localstatedir/lib/z-push
%attr(770,root,z-push) %dir %_localstatedir/log/z-push

%_sbindir/z-push-admin
%_sbindir/z-push-top

%_mandir/man8/z-push-admin.8*
%_mandir/man8/z-push-top.8*

# CALDAV
%files -n %name-backend-caldav
%defattr(-, root, root)
%dir %zpush_dir/backend
%dir %zpush_dir/backend/caldav
%zpush_dir/backend/caldav/
%dir %_sysconfdir/z-push
%config(noreplace) %attr(0640,root,z-push) %_sysconfdir/z-push/caldav.conf.php

# CARDDAV
%files -n %name-backend-carddav
%defattr(-, root, root)
%dir %zpush_dir/backend
%dir %zpush_dir/backend/carddav
%zpush_dir/backend/carddav/
%dir %_sysconfdir/z-push
%config(noreplace) %attr(0640,root,z-push) %_sysconfdir/z-push/carddav.conf.php

# COMBINED
%files -n %name-backend-combined
%defattr(-, root, root)
%dir %zpush_dir/backend
%dir %zpush_dir/backend/combined
%zpush_dir/backend/combined/
%dir %_sysconfdir/z-push
%config(noreplace) %attr(0640,root,z-push) %_sysconfdir/z-push/combined.conf.php

# IMAP
%files -n %name-backend-imap
%defattr(-, root, root)
%dir %zpush_dir/backend
%dir %zpush_dir/backend/imap
%zpush_dir/backend/imap/
%dir %_sysconfdir/z-push
%config(noreplace) %attr(0640,root,z-push) %_sysconfdir/z-push/imap.conf.php

# LDAP
%files -n %name-backend-ldap
%defattr(-, root, root)
%dir %zpush_dir/backend
%dir %zpush_dir/backend/ldap
%zpush_dir/backend/ldap/
%dir %_sysconfdir/z-push
%config(noreplace) %attr(0640,root,z-push) %_sysconfdir/z-push/ldap.conf.php

# IPC-SHAREDMEMORY
%files -n %name-ipc-sharedmemory
%defattr(-, root, root)
%dir %zpush_dir/backend
%dir %zpush_dir/backend/ipcsharedmemory/
%zpush_dir/backend/ipcsharedmemory

# IPC-MEMCACHED
%files -n %name-ipc-memcached
%defattr(-, root, root)
%dir %zpush_dir/backend
%dir %zpush_dir/backend/ipcmemcached
%zpush_dir/backend/ipcmemcached/
%dir %_sysconfdir/z-push
%config(noreplace) %attr(0640,root,z-push) %_sysconfdir/z-push/memcached.conf.php

# GALSEARCH-LDAP
%files -n %name-galsearch-ldap
%defattr(-, root, root)
%dir %zpush_dir/backend
%dir %zpush_dir/backend/searchldap
%zpush_dir/backend/searchldap/
%dir %_sysconfdir/z-push
%config(noreplace) %attr(0640,root,z-push) %_sysconfdir/z-push/galsearch-ldap.conf.php

# STATE-SQL
%files -n %name-state-sql
%defattr(-, root, root)
%dir %zpush_dir/backend
%dir %zpush_dir/backend/sqlstatemachine
%zpush_dir/backend/sqlstatemachine/
%zpush_dir/tools/migrate-filestates-to-db.php
%dir %_sysconfdir/z-push
%config(noreplace) %attr(0640,root,z-push) %_sysconfdir/z-push/state-sql.conf.php

# AUTODISCOVER
%files -n %name-autodiscover
%defattr(-, root, root)
%dir %zpush_dir/autodiscover
%zpush_dir/autodiscover/
%dir %_sysconfdir/z-push
%config(noreplace) %attr(0640,root,z-push) %_sysconfdir/z-push/autodiscover.conf.php

# CONFIG
%files -n %name-config-apache
%dir %apache_dir
%dir %apache_dir/conf.d
%config(noreplace) %attr(0640,root,z-push) %apache_dir/conf.d/z-push.conf

%files -n %name-config-apache-autodiscover
%dir %apache_dir
%dir %apache_dir/conf.d
%config(noreplace) %attr(0640,root,z-push) %apache_dir/conf.d/z-push-autodiscover.conf

# NGINX CONFIG
%files -n %name-config-nginx
%dir %_sysconfdir/nginx
%dir %_sysconfdir/nginx/sites-available
%dir %_sysconfdir/nginx/snippets
%config(noreplace) %attr(0640,nginx,z-push) %_sysconfdir/nginx/sites-available/z-push.conf
%config(noreplace) %attr(0640,nginx,z-push) %_sysconfdir/nginx/snippets/z-push-autodiscover.conf
%config(noreplace) %attr(0640,nginx,z-push) %_sysconfdir/nginx/snippets/z-push-php.conf

%changelog
